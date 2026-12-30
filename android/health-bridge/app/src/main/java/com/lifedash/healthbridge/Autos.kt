package com.lifedash.healthbridge

import org.json.JSONArray
import org.json.JSONObject

/** An automation picked for this app on the dashboard. With asks, a step in it asks first, so the phone does too. */
data class Auto(val id: Long, val name: String, val does: List<String>, val asks: Boolean) {
    fun toJson(): JSONObject = JSONObject().put("id", id).put("name", name).put("does", JSONArray(does)).put("asks", asks)
}

/** How the last run started here went. */
data class AutoRun(val at: Long, val state: String, val said: String) {
    fun going(now: Long): Boolean = state == GOING && now - at in 0 until GOING_MS

    /** Shown for a while. An old "Done" on a widget would look like a new one. */
    fun shown(now: Long): Boolean = if (state == GOING) going(now) else now - at in 0 until SHOWN_MS

    fun toJson(): JSONObject = JSONObject().put("at", at).put("state", state).put("said", said)

    companion object {
        const val GOING = "going"
        const val DONE = "done"

        /** It started and goes on by itself, such as after a wait. */
        const val STARTED = "started"
        const val FAILED = "failed"
        private const val GOING_MS = 3 * 60_000L
        private const val SHOWN_MS = 10 * 60_000L

        fun fromJson(row: JSONObject): AutoRun = AutoRun(row.getLong("at"), row.getString("state"), row.optString("said"))
    }
}

/** The automations on the phone. No Android classes, so a plain test can run it. */
object Autos {
    /** A tap that could not go out this long ago is dropped. Nobody expects a door to open an hour later. */
    const val LIFE_MS = 60_000L

    /** The part of GET /phone, or null from a dashboard that does not know it yet. */
    fun fromAnswer(answer: JSONObject): List<Auto>? = answer.optJSONArray("automations")?.let(::list)

    fun list(rows: JSONArray): List<Auto> = (0 until rows.length()).map { rows.getJSONObject(it) }.map { row ->
        val does = row.optJSONArray("does") ?: JSONArray()
        Auto(row.getLong("id"), row.getString("name"), (0 until does.length()).map { does.getString(it) }, row.optBoolean("asks", true))
    }

    /** What the dashboard says of the run. again means that an earlier try of the same tap got there. */
    fun outcome(answer: JSONObject, now: Long): AutoRun {
        val run = answer.optJSONObject("run") ?: return AutoRun(now, AutoRun.STARTED, "")
        val results = run.optJSONArray("results") ?: JSONArray()
        val steps = (0 until results.length()).map { results.getJSONObject(it) }
        return when (run.optString("status")) {
            "done" -> AutoRun(now, AutoRun.DONE, "")
            "failed", "stopped" -> {
                val wrong = steps.firstOrNull { !it.optBoolean("ok", true) } ?: steps.lastOrNull()
                AutoRun(now, AutoRun.FAILED, wrong?.let { it.optString("error").ifBlank { it.optString("note") } }.orEmpty())
            }
            else -> AutoRun(now, AutoRun.STARTED, "")
        }
    }
}
