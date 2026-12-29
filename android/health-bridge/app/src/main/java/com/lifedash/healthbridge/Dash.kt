package com.lifedash.healthbridge

import android.content.Context
import android.os.Build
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
import org.json.JSONException
import org.json.JSONObject
import java.io.IOException
import java.util.UUID
import java.util.concurrent.TimeUnit

/**
 * Timers and water on this phone. A tap shows at once, waits in the outbox, and is sent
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
                send(api, state)
                read(api, state)
                if (notes) readNotes(api, state)
                ""
            } catch (error: IOException) {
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

    private fun send(api: DashboardApi, state: PhoneState) {
        synchronized(lock) { state.outbox = state.outbox.fresh(System.currentTimeMillis()) }
        while (true) {
            val row = state.outbox.items().firstOrNull() ?: return
            try {
                deliver(api, state, row)
            } catch (error: ApiException) {
                if (!Outbox.final(error.code)) throw error
            }
            synchronized(lock) { state.outbox = state.outbox.without(row.getString("uid")) }
        }
    }

    private fun deliver(api: DashboardApi, state: PhoneState, row: JSONObject) {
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

    /** An older token cannot read these. Timers and water still work, and the app says what to do. */
    private fun readNotes(api: DashboardApi, state: PhoneState) {
        try {
            val answer = api.get("/notifications?phone=1")
            synchronized(lock) {
                val leaving = state.outbox.items().filter { it.getString("kind") == Outbox.READ }.map { it.getLong("id") }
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

    fun addWater(context: Context, ml: Int) {
        val state = PhoneState(context)
        push(context, state, JSONObject().put("kind", Outbox.WATER).put("ml", ml).put("date", state.today())) {}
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
            state.outbox = state.outbox.plus(row.put("uid", UUID.randomUUID().toString()).put("at", System.currentTimeMillis()))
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
