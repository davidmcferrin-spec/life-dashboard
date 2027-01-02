package com.lifedash.healthbridge

import android.content.Context
import android.net.ConnectivityManager
import android.net.NetworkCapabilities
import android.os.Build
import android.util.Base64
import androidx.work.Constraints
import androidx.work.CoroutineWorker
import androidx.work.ExistingPeriodicWorkPolicy
import androidx.work.ExistingWorkPolicy
import androidx.work.NetworkType
import androidx.work.OneTimeWorkRequest
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.OutOfQuotaPolicy
import androidx.work.PeriodicWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.WorkerParameters
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.delay
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.coroutines.withContext
import org.json.JSONArray
import org.json.JSONException
import org.json.JSONObject
import java.io.File
import java.io.IOException
import java.time.Instant
import java.util.UUID
import java.util.concurrent.TimeUnit

/**
 * Timers, water, drinks, the bowel and pee logs, meals, and the lists on this phone. A tap shows at once, waits in the outbox, and is sent
 * by whichever comes first: the open app or a background worker.
 */
object Dash {
    private val network = Mutex()
    private val lock = Any()

    /** Send what is waiting, then read the dashboard. Returns a problem to show, or an empty string. */
    suspend fun refresh(context: Context, notes: Boolean = true): String = withContext(Dispatchers.IO) {
        val app = context.applicationContext
        val store = SettingsStore(app)
        if (store.baseUrl.isBlank() || store.token.isBlank()) {
            return@withContext ""
        }
        network.withLock {
            val state = PhoneState(app)
            val problem = try {
                val api = DashboardApi(store)
                val held = send(app, api, state)
                read(api, state)
                if (notes) {
                    readBowel(api, state)
                    readLists(api, state)
                    readNotes(api, state)
                }
                answered(app, state)
                held
            } catch (error: IOException) {
                if (Silence.counts((error as? ApiException)?.code)) silent(app, state) else answered(app, state)
                if (error is ApiException) error.message.orEmpty() else "The dashboard did not answer. Taps are saved and sent later."
            } catch (_: JSONException) {
                "The dashboard answer was not understood. It may need an update."
            }
            state.problem = problem
            Alarms.sync(app)
            Notes.sync(app)
            Widgets.update(app)
            problem
        }
    }

    /** Returns what to say about taps that the dashboard cannot take yet. */
    private fun send(context: Context, api: DashboardApi, state: PhoneState): String {
        val held = mutableSetOf<String>()
        var problem = ""
        synchronized(lock) { state.outbox = state.outbox.fresh(System.currentTimeMillis()) }
        while (true) {
            val row = state.outbox.items().firstOrNull { it.getString("uid") !in held && it.getString("kind") !in held } ?: return problem
            val kind = row.getString("kind")
            val sent = if (kind == Outbox.PLACE) state.outbox.places() else listOf(row)
            try {
                if (kind == Outbox.PLACE) {
                    api.post("/phone/location", JSONObject().put("points", JSONArray(sent.map { it.getJSONObject("point") })))
                } else {
                    deliver(context, api, state, row)
                }
            } catch (error: ApiException) {
                if (Outbox.waits(kind, error.code)) {
                    // The lists and places each have one path, so the rest of them would hear the same.
                    held += if (kind == Outbox.TAP || kind == Outbox.PLACE) kind else row.getString("uid")
                    problem = if (error.code == 404) "Update the dashboard to match this app. What it cannot take yet is kept on this phone." else error.message.orEmpty()
                    continue
                }
                if (!Outbox.final(error.code)) throw error
                if (kind == Outbox.TAP || kind == Outbox.ANSWER) Notes.refused(context, words(row), error.message.orEmpty())
            }
            synchronized(lock) { state.outbox = state.outbox.without(sent.map { it.getString("uid") }.toSet()) }
            // The photo leaves with its row, so a phone that stops in between only sends it twice.
            row.optString("file").takeIf { it.isNotEmpty() }?.let { File(photos(context), it).delete() }
        }
    }

    /** What a refused tap was about, for its notification. */
    private fun words(row: JSONObject): String = row.optString("title").ifBlank { row.optJSONObject("body")?.optString("text").orEmpty() }.take(80)

    fun photos(context: Context): File = File(context.filesDir, "shared").apply { mkdirs() }

    private fun deliver(context: Context, api: DashboardApi, state: PhoneState, row: JSONObject) {
        when (row.getString("kind")) {
            Outbox.WATER -> {
                val answer = api.post(
                    "/health/water",
                    JSONObject().put("ml", row.getInt("ml")).put("client_id", row.getString("uid")).put("date", row.getString("date")),
                )
                synchronized(lock) { state.saveWater(answer) }
            }
            Outbox.NEW_TIMER -> {
                val body = JSONObject(row.getJSONObject("body").toString())
                if (!body.isNull("ends_at")) {
                    val left = (body.getLong("ends_at") - System.currentTimeMillis() + 500) / 1000
                    // It already rang here. There is nothing left to share.
                    if (left < 1) return
                    body.put("remaining_seconds", left)
                }
                body.remove("ends_at")
                val id = api.post("/timers", body).getJSONObject("timer").getLong("id")
                synchronized(lock) { state.outbox = state.outbox.named(row.getString("key"), id) }
            }
            Outbox.ACTION -> {
                val id = row.getLong("id")
                if (id > 0) api.post("/timers/$id/${row.getString("action")}", JSONObject())
            }
            Outbox.DRINK -> {
                val answer = api.post(
                    "/health/water/drinks",
                    JSONObject().put("kind", row.getString("drink")).put("logged_at", Instant.ofEpochMilli(row.getLong("at")).toString()).put("client_id", row.getString("uid")),
                )
                synchronized(lock) { state.saveWater(answer) }
            }
            Outbox.BOWEL -> {
                val entry = api.post("/health/bowel", Bowel.body(row)).getJSONObject("entry")
                synchronized(lock) {
                    // An older time picked by hand is not the newest one.
                    val told = Bowel.last(state.bowelEntry, emptyList())
                    if (told == null || row.getLong("logged") >= told.at) state.bowelEntry = entry.put("tap", row.getString("uid"))
                }
            }
            Outbox.UNDO -> {
                val body = JSONObject().put("client_id", row.getString("tap"))
                if (row.getString("drink").isEmpty()) {
                    api.post("/health/bowel/undo", body)
                    if (state.bowelEntry?.optString("tap") == row.getString("tap")) state.bowelEntry = null
                    readBowel(api, state)
                } else {
                    val answer = api.post("/health/water/drinks/undo", body)
                    synchronized(lock) { state.saveWater(answer) }
                }
            }
            Outbox.TAP -> {
                val body = JSONObject(row.getJSONObject("body").toString()).put("client_id", row.getString("uid"))
                val photo = row.optString("file").takeIf { it.isNotEmpty() }?.let { File(photos(context), it) }
                if (photo != null && photo.exists()) {
                    body.put("filename", "shared.jpg").put("alt", "Shared photo").put("content_base64", Base64.encodeToString(photo.readBytes(), Base64.NO_WRAP))
                } else if (photo != null && body.optString("text").isEmpty()) {
                    return
                }
                api.post("/phone/tap", body)
                synchronized(lock) { state.lists = Lists.taken(state.lists, row) }
            }
            Outbox.ANSWER -> try {
                val told = api.post("/phone/ask/${row.getLong("ask")}", JSONObject().put("yes", row.getBoolean("yes"))).optString("answer")
                if (told == "late") Notes.refused(context, words(row), context.getString(R.string.ask_late))
            } catch (error: ApiException) {
                if (error.code != 403) throw error
                Notes.refused(context, words(row), error.message.orEmpty())
            }
            Outbox.READ -> try {
                api.post("/notifications/${row.getLong("id")}/read", JSONObject())
            } catch (error: ApiException) {
                // A token without this scope must not hold up the water and timers behind it.
                if (error.code != 403) throw error
            }
        }
    }

    private fun read(api: DashboardApi, state: PhoneState) {
        // Water goes first so the timers answer comes over an open connection, with no set-up time in it.
        val water = api.get("/health/water")
        val asked = System.currentTimeMillis()
        val timers = api.get("/timers")
        val answered = System.currentTimeMillis()
        synchronized(lock) {
            state.saveWater(water)
            // A tap made while this read was on its way is newer than the answer.
            if (state.outbox.items().none { it.getString("kind") in setOf(Outbox.NEW_TIMER, Outbox.ACTION) }) {
                state.timers = DashTimer.fromAnswer(timers, DashTimer.middle(asked, answered))
            }
        }
    }

    /** Not having an answer here is no reason to hold up the rest. The last one known stays. */
    private fun readBowel(api: DashboardApi, state: PhoneState) {
        try {
            val last = api.get("/health/bowel/latest").optJSONObject("last")
            val known = state.bowelEntry
            // Keep the tap's own id, so it can still be undone.
            if (last != null && known != null && last.optLong("id") == known.optLong("id")) last.put("tap", known.optString("tap"))
            synchronized(lock) { state.bowelEntry = last }
        } catch (error: ApiException) {
            if (error.code !in 300..499) throw error
        }
    }

    /** An older dashboard has no such path, and Cloudflare Access may still hold it. The rest of the app works without. */
    private fun readLists(api: DashboardApi, state: PhoneState) {
        try {
            val answer = api.get("/phone")
            val lists = Lists.fromAnswer(answer)
            synchronized(lock) { state.lists = lists }
            state.automations = Autos.fromAnswer(answer)
            state.listsRefused = ""
        } catch (error: ApiException) {
            if (error.code !in 300..499) throw error
            state.listsRefused = if (error.code == 404) "" else error.message.orEmpty()
        }
    }

    private fun answered(context: Context, state: PhoneState) {
        if (state.silence == Silence.NONE) return
        state.silence = Silence.NONE
        Notes.answered(context)
    }

    /** Only a phone that is online can say anything about the dashboard. */
    private fun silent(context: Context, state: PhoneState) {
        val manager = context.getSystemService(ConnectivityManager::class.java)
        val online = manager.getNetworkCapabilities(manager.activeNetwork)?.hasCapability(NetworkCapabilities.NET_CAPABILITY_VALIDATED) == true
        if (!online) return
        val now = state.silence.missed(System.currentTimeMillis())
        val due = now.due() && Alarms.allowed(context)
        state.silence = if (due) now.copy(told = true) else now
        if (due) Notes.silent(context, now.first)
    }

    /** An older token cannot read these. Timers and water still work, and the app says what to do. */
    private fun readNotes(api: DashboardApi, state: PhoneState) {
        try {
            val answer = api.get("/notifications?phone=1")
            synchronized(lock) {
                val leaving = state.outbox.items().filter { it.getString("kind") in setOf(Outbox.READ, Outbox.ANSWER) }.map { it.getLong("id") }
                state.saveNotes(Note.fromAnswer(answer).filter { it.id !in leaving }, Note.newest(answer))
            }
            state.notesRefused = false
        } catch (error: ApiException) {
            // A dashboard from before notifications answers 404.
            if (error.code !in setOf(403, 404)) throw error
            state.notesRefused = error.code == 403
        }
    }

    /** Dismissed here, so it is read everywhere. */
    fun readNote(context: Context, id: Long) {
        if (id <= 0) return
        val state = PhoneState(context)
        push(context, state, JSONObject().put("kind", Outbox.READ).put("id", id)) {
            state.notes = state.notes.filter { it.id != id }
        }
        Notes.quiet(context, id)
    }

    /** Yes or no to what an automation asks. The dashboard closes the notification everywhere. */
    fun answer(context: Context, id: Long, yes: Boolean) {
        val state = PhoneState(context)
        val note = state.notes.firstOrNull { it.id == id && it.ask > 0 } ?: return
        push(context, state, JSONObject().put("kind", Outbox.ANSWER).put("id", id).put("ask", note.ask).put("yes", yes).put("title", note.title)) {
            state.notes = state.notes.filter { it.id != id }
        }
        Notes.quiet(context, id)
    }

    fun addWater(context: Context, ml: Int) {
        val state = PhoneState(context)
        push(context, state, JSONObject().put("kind", Outbox.WATER).put("ml", ml).put("date", state.today())) {}
    }

    /** One AG1 or coffee, now. A second AG1 on the same day is not a new one. */
    fun addDrink(context: Context, drink: String) {
        val state = PhoneState(context)
        val drinks = state.drinks()
        if (drink == Drinks.AG1 && drinks.ag1At != null) return
        val row = JSONObject().put("kind", Outbox.DRINK).put("drink", drink).put("ml", drinks.ml(drink)).put("date", state.today())
        push(context, state, row) { state.lastTap = row }
    }

    fun addPee(context: Context) {
        val state = PhoneState(context)
        val row = Tap.pee(System.currentTimeMillis(), state.today())
        push(context, state, row) { state.lastTap = row }
    }

    fun addMeal(context: Context, meal: Line) {
        val state = PhoneState(context)
        val row = Tap.meal(meal, System.currentTimeMillis(), state.today())
        push(context, state, row) { state.lastTap = row }
    }

    fun addBowel(context: Context, type: Int, at: Long = System.currentTimeMillis(), tags: List<String> = emptyList(), notes: String = "") {
        val state = PhoneState(context)
        val row = JSONObject().put("kind", Outbox.BOWEL).put("type", type).put("logged", at).put("tags", JSONArray(tags)).put("notes", notes)
        push(context, state, row) { state.lastTap = row }
    }

    /**
     * Take back the last drink, bowel, pee, or meal tap. The dashboard is told even when the tap still waits here,
     * because it may be on its way out. An id the dashboard never saw removes nothing.
     */
    fun undo(context: Context) {
        val state = PhoneState(context)
        val tap = state.lastTap ?: return
        val uid = tap.getString("uid")
        val waits = state.outbox.items().any { it.getString("uid") == uid }
        val row = if (tap.getString("kind") == Outbox.TAP) Tap.undo(tap, waits) else JSONObject().put("kind", Outbox.UNDO).put("tap", uid).put("drink", tap.optString("drink")).put("sent", !waits)
            .put("date", tap.optString("date")).put("ml", if (waits) 0 else -tap.optInt("ml"))
        push(context, state, row) {
            state.outbox = state.outbox.without(uid)
            state.lastTap = null
        }
    }

    /** A todo or something to buy. */
    fun addLine(context: Context, which: String, text: String) = push(context, PhoneState(context), Lists.add(which, text)) {}

    fun check(context: Context, which: String, line: Line) {
        val state = PhoneState(context)
        val row = Lists.check(which, line, true)
        push(context, state, row) { state.lastCheck = row }
    }

    /** Put the last checked line back. */
    fun uncheck(context: Context) {
        val state = PhoneState(context)
        val last = state.lastCheck ?: return
        val line = Line(last.getJSONObject("body").getLong("id"), last.getString("title"), last.getString("extra"))
        push(context, state, Lists.check(last.getString("which"), line, false)) { state.lastCheck = null }
    }

    /** Words, a photo in the photos folder, or both, for the vault page of shared things. */
    fun share(context: Context, text: String, photo: String?) = push(
        context, PhoneState(context), Lists.add(Lists.NOTE, text).put("file", photo.orEmpty()),
    ) {}

    fun addPlace(context: Context, point: JSONObject) {
        val state = PhoneState(context)
        push(context, state, JSONObject().put("kind", Outbox.PLACE).put("point", point)) {}
    }

    /** Reports that were not sent yet, when the person turns this off. */
    fun forgetPlaces(context: Context) {
        val state = PhoneState(context)
        synchronized(lock) {
            state.outbox = state.outbox.without(state.outbox.items().filter { it.getString("kind") == Outbox.PLACE }.map { it.getString("uid") }.toSet())
        }
    }

    /** start, pause, stop, or snooze. */
    fun act(context: Context, key: String, action: String) {
        val state = PhoneState(context)
        val timer = state.timers.firstOrNull { it.key == key } ?: return
        val row = JSONObject().put("kind", Outbox.ACTION).put("key", key).put("id", timer.id).put("action", action)
        push(context, state, row) {
            val now = System.currentTimeMillis()
            state.timers = state.timers.map { if (it.key == key) it.after(action, now) else it }
                // One the dashboard has not seen yet leaves the list. The stop goes out after the create.
                .filterNot { it.key == key && it.id < 0 && action == "stop" }
        }
        if (action == "stop" || action == "snooze") Alarms.quiet(context, key)
    }

    /** Start a countdown, or a stopwatch when seconds is null. It rings here even with no connection. */
    fun newTimer(context: Context, name: String, seconds: Long?, sound: String, snoozeMinutes: Int, keep: Boolean, ringPod: Boolean = true) {
        val state = PhoneState(context)
        val external = DashTimer.PHONE_PREFIX + UUID.randomUUID()
        val now = System.currentTimeMillis()
        val ends = seconds?.let { now + it * 1000 }
        val body = JSONObject().put("name", name).put("mode", if (seconds == null) "up" else "down")
            .put("duration_seconds", seconds ?: JSONObject.NULL).put("sound", sound).put("snooze_minutes", snoozeMinutes)
            .put("keep", keep).put("ring_pod", ringPod).put("origin", "phone").put("external_id", external).put("start", true)
            .put("ends_at", ends ?: JSONObject.NULL)
        push(context, state, JSONObject().put("kind", Outbox.NEW_TIMER).put("key", external).put("body", body)) {
            state.timers = state.timers + DashTimer(
                id = -now, externalId = external, name = name, mode = if (seconds == null) "up" else "down", state = DashTimer.RUNNING,
                durationSeconds = seconds, startedAt = now, endsAt = ends, finishedAt = null, heldSeconds = seconds ?: 0,
                sound = sound, ringSeconds = 60, snoozeMinutes = snoozeMinutes, ringPhone = true,
            )
        }
    }

    private fun push(context: Context, state: PhoneState, row: JSONObject, show: () -> Unit) {
        synchronized(lock) {
            val kept = if (row.getString("kind") == Outbox.PLACE) state.outbox.roomForPlace() else state.outbox
            state.outbox = kept.plus(row.put("uid", UUID.randomUUID().toString()).put("at", System.currentTimeMillis()))
            show()
        }
        Alarms.sync(context)
        Widgets.update(context)
        sendSoon(context)
    }

    fun sendSoon(context: Context) {
        // A new tap should not wait behind an earlier try that is backing off. Every tap is safe to send twice.
        WorkManager.getInstance(context).enqueueUniqueWork("dash-send", ExistingWorkPolicy.REPLACE, soon<DashWorker>())
    }

    /** While this phone rings, ask the dashboard every few seconds whether another device dismissed it. */
    fun followRing(context: Context) {
        WorkManager.getInstance(context).enqueueUniqueWork("dash-ring", ExistingWorkPolicy.REPLACE, soon<RingWorker>())
    }

    private inline fun <reified W : CoroutineWorker> soon(): OneTimeWorkRequest {
        val request = OneTimeWorkRequestBuilder<W>().setConstraints(online())
        // Android 12 and newer run this at once, also with the screen off. Older ones need a notification for that.
        if (Build.VERSION.SDK_INT >= 31) request.setExpedited(OutOfQuotaPolicy.RUN_AS_NON_EXPEDITED_WORK_REQUEST)
        return request.build()
    }

    /** Picks up timers started on another device. Android allows no less than 15 minutes. */
    fun watch(context: Context) {
        val request = PeriodicWorkRequestBuilder<DashWorker>(15, TimeUnit.MINUTES).setConstraints(online()).build()
        WorkManager.getInstance(context).enqueueUniquePeriodicWork("dash-read", ExistingPeriodicWorkPolicy.KEEP, request)
        Notes.arm(context)
    }

    private fun online() = Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build()
}

class DashWorker(context: Context, params: WorkerParameters) : CoroutineWorker(context, params) {
    override suspend fun doWork(): Result {
        val problem = Dash.refresh(applicationContext)
        val waiting = PhoneState(applicationContext).outbox.size > 0
        Updates.check(applicationContext)
        Updates.tell(applicationContext)
        return if (problem.isNotEmpty() && waiting && runAttemptCount < 8) Result.retry() else Result.success()
    }
}

/** Each read quiets a timer that is no longer finished. The last one is made when the ring time is over. */
class RingWorker(context: Context, params: WorkerParameters) : CoroutineWorker(context, params) {
    override suspend fun doWork(): Result {
        do {
            Dash.refresh(applicationContext)
            val ringing = DashTimer.anyRinging(PhoneState(applicationContext).timers, System.currentTimeMillis())
            if (ringing) delay(EVERY_MS)
        } while (ringing)
        return Result.success()
    }

    private companion object {
        const val EVERY_MS = 3_000L
    }
}
