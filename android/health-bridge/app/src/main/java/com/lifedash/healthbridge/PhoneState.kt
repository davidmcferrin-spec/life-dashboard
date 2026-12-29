package com.lifedash.healthbridge

import android.content.Context
import org.json.JSONArray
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

    var problem: String
        get() = prefs.getString("problem", "").orEmpty()
        set(value) = prefs.edit().putString("problem", value).apply()

    var ounces: Boolean
        get() = prefs.getBoolean("ounces", java.util.Locale.getDefault().country == "US")
        set(value) = prefs.edit().putBoolean("ounces", value).apply()

    fun saveWater(date: String, total: Int, goal: Int) {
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

    private fun array(key: String): JSONArray = try {
        JSONArray(prefs.getString(key, "[]"))
    } catch (_: JSONException) {
        JSONArray()
    }

    private fun put(key: String, value: JSONArray) = prefs.edit().putString(key, value.toString()).apply()
}
