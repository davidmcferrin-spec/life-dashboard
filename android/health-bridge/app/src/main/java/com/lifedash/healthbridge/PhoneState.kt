package com.lifedash.healthbridge

import android.content.Context
import org.json.JSONArray
import org.json.JSONObject
import org.json.JSONException
import java.time.LocalDate

/** What the app and its widgets show between reads. No address and no token is kept here. */
class PhoneState(context: Context) {
    private val prefs = context.getSharedPreferences("dash_state", Context.MODE_PRIVATE)

    var timers: List<DashTimer>
        get() = DashTimer.fromSaved(array("timers"))
        set(value) = put("timers", JSONArray(value.map { it.toJson() }))

    var outbox: Outbox
        get() = Outbox(array("outbox"))
        set(value) = put("outbox", value.toJson())

    /** Timer keys with an alarm set, so a removed timer's alarm can be cleared. */
    var scheduled: Set<String>
        get() = prefs.getStringSet("scheduled", emptySet()).orEmpty().toSet()
        set(value) = prefs.edit().putStringSet("scheduled", value).apply()

    val waterDate: String get() = prefs.getString("water_date", "").orEmpty()
    val waterTotal: Int get() = prefs.getInt("water_total", 0)
    val waterGoal: Int get() = prefs.getInt("water_goal", 0)

    /** Loading the older health data. */
    var past: Past
        get() = Past.fromJson(JSONObject(prefs.getString("past", null) ?: "{}"))
        set(value) = synchronized(LOCK) { prefs.edit().putString("past", value.toJson().toString()).apply() }

    /** A step of it. One that was stopped or started over meanwhile stays as it is. */
    fun movePast(change: (Past) -> Past) = synchronized(LOCK) {
        val now = past
        if (now.state == Past.RUNNING) past = change(now)
    }

    var problem: String
        get() = prefs.getString("problem", "").orEmpty()
        set(value) = prefs.edit().putString("problem", value).apply()

    /** A newer build seen on GitHub, and when to look again. */
    var update: Release?
        get() {
            val code = prefs.getLong("update_code", 0)
            return if (code == 0L) null else Release(
                prefs.getString("update_name", "").orEmpty(), code,
                prefs.getString("update_url", "").orEmpty(), prefs.getString("update_sha256", "").orEmpty(),
            )
        }
        set(value) = prefs.edit().putLong("update_code", value?.code ?: 0).putString("update_name", value?.name)
            .putString("update_url", value?.url).putString("update_sha256", value?.sha256).apply()

    var updateDue: Long
        get() = prefs.getLong("update_due", 0)
        set(value) = prefs.edit().putLong("update_due", value).apply()

    var updateTold: Long
        get() = prefs.getLong("update_told", 0)
        set(value) = prefs.edit().putLong("update_told", value).apply()

    /** Keep a connection open so alerts arrive at once. */
    var live: Boolean
        get() = prefs.getBoolean("live", false)
        set(value) = prefs.edit().putBoolean("live", value).apply()

    /** When the next check with the app closed is due, or 0. */
    var checkDue: Long
        get() = prefs.getLong("check_due", 0)
        set(value) = prefs.edit().putLong("check_due", value).apply()

    /** When this phone last ran a check by itself, or 0. */
    var checkRan: Long
        get() = prefs.getLong("check_ran", 0)
        set(value) = prefs.edit().putLong("check_ran", value).apply()

    /** When a check was last found to be held back, or 0. */
    var checkHeld: Long
        get() = prefs.getLong("check_held", 0)
        set(value) = prefs.edit().putLong("check_held", value).apply()

    /** Unread dashboard notifications, newest first. */
    var notes: List<Note>
        get() = Note.fromSaved(array("notes"))
        set(value) = put("notes", JSONArray(value.map { it.toJson() }))

    /** The token on this phone lacks the notification scopes. */
    var notesRefused: Boolean
        get() = prefs.getBoolean("notes_refused", false)
        set(value) = prefs.edit().putBoolean("notes_refused", value).apply()

    /** The todos and the shopping list at the last read, or null before the first. */
    var lists: JSONObject?
        get() = saved("lists")
        set(value) = prefs.edit().putString("lists", value?.toString()).apply()

    fun lines(which: String): List<Line> = Lists.of(lists, outbox.items(), which)

    /** The automations picked for the phone, or null before the first read and from an older dashboard. */
    var automations: List<Auto>?
        get() = if (prefs.contains("autos")) Autos.list(array("autos")) else null
        set(value) = if (value == null) prefs.edit().remove("autos").apply() else put("autos", JSONArray(value.map { it.toJson() }))

    fun run(id: Long): AutoRun? = saved("run_$id")?.let(AutoRun::fromJson)

    fun saveRun(id: Long, run: AutoRun) = prefs.edit().putString("run_$id", run.toJson().toString()).apply()

    /** False while it still runs, so a double tap runs it once. */
    fun claimRun(id: Long, now: Long): Boolean = synchronized(LOCK) {
        if (run(id)?.going(now) == true) return false
        saveRun(id, AutoRun(now, AutoRun.GOING, ""))
        true
    }

    /** What an automation widget runs. Its name stays with it, to show when the automation is gone. */
    fun picked(widget: Int): Auto? = saved("pick_$widget")?.let { Autos.list(JSONArray().put(it)).first() }

    fun pick(widget: Int, auto: Auto?) = prefs.edit().putString("pick_$widget", auto?.toJson()?.toString()).apply()

    /** Why the lists cannot be read, or blank. */
    var listsRefused: String
        get() = prefs.getString("lists_refused", "").orEmpty()
        set(value) = prefs.edit().putString("lists_refused", value).apply()

    /** The list that the app and its widget show. */
    var listShown: String
        get() = prefs.getString("list_shown", Lists.TODO) ?: Lists.TODO
        set(value) = prefs.edit().putString("list_shown", if (value == Lists.SHOPPING) value else Lists.TODO).apply()

    /** The newest line checked off here, so it can be put back for a while. */
    var lastCheck: JSONObject?
        get() = saved("last_check")?.takeIf { System.currentTimeMillis() - it.getLong("at") in 0 until UNCHECK_MS }
        set(value) = prefs.edit().putString("last_check", value?.toString()).apply()

    var silence: Silence
        get() = Silence(prefs.getLong("silent_first", 0), prefs.getLong("silent_last", 0), prefs.getInt("silent_count", 0), prefs.getBoolean("silent_told", false))
        set(value) = prefs.edit().putLong("silent_first", value.first).putLong("silent_last", value.last)
            .putInt("silent_count", value.count).putBoolean("silent_told", value.told).apply()

    /** Minutes between two reports of where this phone is. 0 is off, which it is until the person picks one. */
    var whereEvery: Int
        get() = prefs.getInt("where_every", 0)
        set(value) = prefs.edit().putInt("where_every", if (value in Where.CHOICES) value else 0).apply()

    var whereAt: Long
        get() = prefs.getLong("where_at", 0)
        set(value) = prefs.edit().putLong("where_at", value).apply()

    /** Whether the last try found a place. Location can be off for the whole phone. */
    var whereFound: Boolean
        get() = prefs.getBoolean("where_found", true)
        set(value) = prefs.edit().putBoolean("where_found", value).apply()

    /** The first answer sets the mark, so a new phone does not show every old one. */
    fun saveNotes(unread: List<Note>, newest: Long) {
        notes = unread
        if (!prefs.contains("notes_shown")) prefs.edit().putLong("notes_shown", newest).apply()
    }

    /** The ones not shown yet. Each is given out once. */
    fun claimNotes(): Set<Long> {
        val shown = prefs.getLong("notes_shown", Long.MAX_VALUE)
        val fresh = notes.map { it.id }.filter { it > shown }.toSet()
        if (fresh.isNotEmpty()) prefs.edit().putLong("notes_shown", fresh.max()).apply()
        return fresh
    }

    /** Set on the dashboard. Until the first answer arrives this is a guess from the phone's region. */
    val waterUnit: String
        get() = prefs.getString("water_unit", null) ?: if (java.util.Locale.getDefault().country == "US") Water.OZ else Water.ML

    /** Takes the dashboard's answer. One older than the unit setting leaves the unit as it was. */
    fun saveWater(answer: JSONObject) {
        val unit = answer.optString("water_unit")
        if (Water.known(unit)) prefs.edit().putString("water_unit", unit).apply()
        saveWater(answer.getString("date"), answer.getInt("total_ml"), answer.getInt("goal_ml"))
        answer.optJSONObject("drinks")?.let { drinks -> prefs.edit().putString("drinks", drinks.toString()).apply() }
    }

    private fun saveWater(date: String, total: Int, goal: Int) {
        prefs.edit().putString("water_date", date).putInt("water_total", total).putInt("water_goal", goal)
            .putString("water_seen", LocalDate.now().toString()).apply()
    }

    /** The dashboard's day, which can differ from this phone's while traveling. */
    fun today(): String {
        val here = LocalDate.now().toString()
        return if (prefs.getString("water_seen", "") == here) waterDate else here
    }

    /** Today's total: the dashboard's, plus the taps it has not seen. Yesterday's total is not today's. */
    fun waterToday(): Int {
        val day = today()
        return ((if (waterDate == day) waterTotal else 0) + outbox.waterFor(day)).coerceAtLeast(0)
    }

    /** Today's AG1 and coffees. */
    fun drinks(): Drinks = today().let { day -> Drinks.of(saved("drinks"), waterDate == day, outbox.items(), day) }

    /** The dashboard's newest bowel movement, or null when it has none. */
    var bowelEntry: JSONObject?
        get() = saved("bowel")
        set(value) = prefs.edit().putString("bowel", value?.toString()).apply()

    fun bowelLast(): Bowel.Last? = Bowel.last(bowelEntry, outbox.items())

    fun pee(): Pee = Pee.of(lists?.optJSONObject(Pee.KIND), outbox.items(), today())

    /** The newest drink, bowel, pee, or meal tap on this phone, so it can be taken back for a while. */
    var lastTap: JSONObject?
        get() = saved("last_tap")?.takeIf { System.currentTimeMillis() - it.getLong("at") in 0 until UNDO_MS }
        set(value) = prefs.edit().putString("last_tap", value?.toString()).apply()

    fun lastWas(kind: String): Boolean = lastTap?.let { Tap.kind(it) == kind } == true

    /** Each finish rings once, however many times it is read. */
    fun claimRing(key: String, finish: Long): Boolean {
        val mark = "$key@${finish / 2000}"
        val near = "$key@${finish / 2000 - 1}"
        val next = "$key@${finish / 2000 + 1}"
        val rung = array("rung").let { rows -> (0 until rows.length()).map { rows.getString(it) } }
        if (mark in rung || near in rung || next in rung) return false
        put("rung", JSONArray((rung + mark).takeLast(40)))
        return true
    }

    private fun saved(key: String): JSONObject? = try {
        prefs.getString(key, null)?.let { JSONObject(it) }
    } catch (_: JSONException) {
        null
    }

    private fun array(key: String): JSONArray = try {
        JSONArray(prefs.getString(key, "[]"))
    } catch (_: JSONException) {
        JSONArray()
    }

    private fun put(key: String, value: JSONArray) = prefs.edit().putString(key, value.toString()).apply()

    companion object {
        /** The pick that opens the page with all of them. */
        const val ALL = -1L
        private val LOCK = Any()
        private const val UNDO_MS = 30 * 60_000L
        private const val UNCHECK_MS = 5 * 60_000L
    }
}
