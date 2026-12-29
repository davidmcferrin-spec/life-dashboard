package com.lifedash.healthbridge

import org.json.JSONArray
import org.json.JSONObject

/**
 * One timer as the dashboard sends it, with its moments moved onto this phone's clock.
 * Nothing here touches Android, so the rules run in plain unit tests.
 */
data class DashTimer(
    val id: Long,
    val externalId: String?,
    val name: String,
    val mode: String,
    val state: String,
    val durationSeconds: Long?,
    val startedAt: Long?,
    val endsAt: Long?,
    val finishedAt: Long?,
    val heldSeconds: Long,
    val sound: String,
    val ringSeconds: Int,
    val snoozeMinutes: Int,
    val ringPhone: Boolean,
) {
    /** The same timer keeps this key before and after the dashboard has seen it. */
    val key: String get() = externalId?.takeIf { it.startsWith(PHONE_PREFIX) } ?: "timer-$id"

    fun stateAt(now: Long): String = if (state == RUNNING && endsAt != null && now >= endsAt) DONE else state

    fun finishTime(): Long? = if (state == DONE) finishedAt else endsAt

    fun ringingAt(now: Long): Boolean {
        val finish = finishTime() ?: return false
        return stateAt(now) == DONE && now - finish < ringSeconds * 1000L
    }

    /** Seconds to show: left on a countdown, gone by on a stopwatch. */
    fun secondsAt(now: Long): Long {
        val current = stateAt(now)
        if (mode == "up") {
            return when (current) {
                RUNNING -> ((now - (startedAt ?: now)) / 1000).coerceAtLeast(0)
                DONE -> (((finishTime() ?: now) - (startedAt ?: now)) / 1000).coerceAtLeast(0)
                else -> heldSeconds
            }
        }
        return when (current) {
            RUNNING -> (((endsAt ?: now) - now + 999) / 1000).coerceAtLeast(0)
            DONE -> 0
            else -> heldSeconds
        }
    }

    /** What the timer looks like right after a tap, before the dashboard has answered. */
    fun after(action: String, now: Long): DashTimer = when (action) {
        "stop" -> copy(state = IDLE, startedAt = null, endsAt = null, finishedAt = null, heldSeconds = if (mode == "up") 0 else durationSeconds ?: 0)
        "pause" -> if (stateAt(now) == RUNNING && mode != "until") copy(state = PAUSED, heldSeconds = secondsAt(now), endsAt = null) else this
        "start" -> when {
            stateAt(now) == RUNNING || mode == "until" -> this
            mode == "up" -> {
                val started = now - (if (state == PAUSED) heldSeconds * 1000 else 0)
                copy(state = RUNNING, startedAt = started, endsAt = durationSeconds?.let { started + it * 1000 }, finishedAt = null)
            }
            else -> {
                val left = if (state == PAUSED) heldSeconds else durationSeconds ?: 0
                copy(state = RUNNING, startedAt = now, endsAt = now + left * 1000, finishedAt = null)
            }
        }
        "snooze" -> if (stateAt(now) == DONE) copy(state = RUNNING, endsAt = now + snoozeMinutes * 60_000L, finishedAt = null) else this
        else -> this
    }

    fun toJson(): JSONObject = JSONObject()
        .put("id", id).put("external_id", externalId ?: JSONObject.NULL).put("name", name).put("mode", mode).put("state", state)
        .put("duration_seconds", durationSeconds ?: JSONObject.NULL).put("started_at", startedAt ?: JSONObject.NULL)
        .put("ends_at", endsAt ?: JSONObject.NULL).put("finished_at", finishedAt ?: JSONObject.NULL)
        .put("held", heldSeconds).put("sound", sound).put("ring_seconds", ringSeconds)
        .put("snooze_minutes", snoozeMinutes).put("ring_phone", ringPhone)

    companion object {
        const val RUNNING = "running"
        const val PAUSED = "paused"
        const val DONE = "done"
        const val IDLE = "idle"
        const val PHONE_PREFIX = "phone-"

        /** The answer from GET /api/v1/timers. The phone's clock can be off, so moments shift by the difference. */
        /** The phone's time when the dashboard read its own clock, taken as halfway through the request. */
        fun middle(asked: Long, answered: Long): Long = asked + (answered - asked) / 2

        fun fromAnswer(answer: JSONObject, phoneNow: Long): List<DashTimer> {
            val shift = phoneNow - answer.getLong("server_now")
            return each(answer.getJSONArray("timers")).map { row ->
                val held = if (row.getString("mode") == "up") row.whole("elapsed_seconds") else row.whole("remaining_seconds")
                read(row, held ?: 0, shift)
            }
        }

        fun fromSaved(rows: JSONArray): List<DashTimer> = each(rows).map { read(it, it.optLong("held"), 0) }

        /** True while this phone still has a sound to stop. */
        fun anyRinging(rows: List<DashTimer>, now: Long): Boolean = rows.any { it.ringPhone && it.ringingAt(now) }

        fun clock(seconds: Long): String {
            val s = seconds.coerceAtLeast(0)
            val tail = (s % 60).toString().padStart(2, '0')
            return if (s >= 3600) "${s / 3600}:${(s % 3600 / 60).toString().padStart(2, '0')}:$tail" else "${s / 60}:$tail"
        }

        /** Ringing first, then the next to finish, then paused, then the saved ones. */
        fun order(rows: List<DashTimer>, now: Long): List<DashTimer> = rows.sortedWith(
            compareBy(
                { listOf(DONE, RUNNING, PAUSED, IDLE).indexOf(it.stateAt(now)) },
                { it.endsAt ?: Long.MAX_VALUE },
                { it.id },
            )
        )

        private fun read(row: JSONObject, held: Long, shift: Long) = DashTimer(
            id = row.getLong("id"),
            externalId = if (row.isNull("external_id")) null else row.getString("external_id"),
            name = row.getString("name"),
            mode = row.getString("mode"),
            state = row.getString("state"),
            durationSeconds = row.whole("duration_seconds"),
            startedAt = row.whole("started_at")?.plus(shift),
            endsAt = row.whole("ends_at")?.plus(shift),
            finishedAt = row.whole("finished_at")?.plus(shift),
            heldSeconds = held,
            sound = row.optString("sound", "chime"),
            ringSeconds = row.optInt("ring_seconds", 60),
            snoozeMinutes = row.optInt("snooze_minutes", 5),
            ringPhone = row.optBoolean("ring_phone", true),
        )

        private fun JSONObject.whole(key: String): Long? = if (isNull(key)) null else getLong(key)

        private fun each(rows: JSONArray): List<JSONObject> = (0 until rows.length()).map { rows.getJSONObject(it) }
    }
}
