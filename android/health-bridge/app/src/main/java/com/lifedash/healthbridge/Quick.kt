package com.lifedash.healthbridge

import org.json.JSONArray
import org.json.JSONObject
import java.time.Instant
import java.time.OffsetDateTime
import java.time.ZoneId
import java.time.format.DateTimeFormatter
import java.util.Locale
import kotlin.math.roundToInt

/**
 * Today's AG1 and coffees: what the dashboard said, plus the taps it has not seen.
 * The dashboard decides what counts as water. [ml] is the same rule, so the total is right before it answers.
 */
data class Drinks(val ag1At: String?, val coffees: Int, val ag1Ml: Int, val coffeeMl: Int, val thatCount: Int) {
    /** The water one more of these adds. AG1 is once a day. */
    fun ml(drink: String): Int = when {
        drink == AG1 -> if (ag1At == null) ag1Ml else 0
        coffees < thatCount -> coffeeMl
        else -> 0
    }

    companion object {
        const val AG1 = "ag1"
        const val COFFEE = "coffee"
        private const val CUP_ML = 237

        /** [answer] is the dashboard's, and [fresh] says it is about [day]. The sizes hold on any day. */
        fun of(answer: JSONObject?, fresh: Boolean, waiting: List<JSONObject>, day: String): Drinks {
            val here = waiting.filter { it.optString("date") == day }
            val taps = here.filter { it.getString("kind") == Outbox.DRINK }
            val undone = here.filter { it.getString("kind") == Outbox.UNDO && it.optBoolean("sent") }.map { it.optString("drink") }
            val told = if (fresh) answer?.optJSONObject("ag1")?.optString("time") else null
            val tapped = taps.firstOrNull { it.getString("drink") == AG1 }?.let { clock(it.getLong("at"), ZoneId.systemDefault()) }
            val coffees = (if (fresh) answer?.optInt("coffees") ?: 0 else 0) + taps.count { it.getString("drink") == COFFEE } - undone.count { it == COFFEE }
            return Drinks(
                ag1At = tapped ?: told.takeIf { AG1 !in undone }, coffees = coffees.coerceAtLeast(0),
                ag1Ml = answer?.optInt("ag1_ml", CUP_ML) ?: CUP_ML, coffeeMl = answer?.optInt("coffee_ml", CUP_ML) ?: CUP_ML,
                thatCount = answer?.optInt("coffees_that_count", 2) ?: 2,
            )
        }

        fun clock(at: Long, zone: ZoneId): String = DateTimeFormatter.ofPattern("h:mm a", Locale.US).withZone(zone).format(Instant.ofEpochMilli(at))
    }
}

/** The bowel log: Bristol types 1 (hard lumps) to 7 (watery). */
object Bowel {
    val TAGS = listOf("strained", "urgent", "incomplete", "smelly", "blood")

    /** The newest entry: the dashboard's, or a later tap it has not seen. An undone one no longer counts. */
    data class Last(val type: Int, val at: Long)

    fun last(answer: JSONObject?, waiting: List<JSONObject>): Last? {
        val undone = waiting.filter { it.getString("kind") == Outbox.UNDO }.map { it.getString("tap") }
        val told = answer?.let { Last(it.getInt("bristol_type"), OffsetDateTime.parse(it.getString("logged_at")).toInstant().toEpochMilli()) }
            .takeIf { answer?.optString("tap").orEmpty().let { tap -> tap.isEmpty() || tap !in undone } }
        val tapped = waiting.filter { it.getString("kind") == Outbox.BOWEL }.map { Last(it.getInt("type"), it.getLong("logged")) }
        return (tapped + listOfNotNull(told)).maxByOrNull { it.at }
    }

    /** "Type 4, 14 h ago" */
    fun said(last: Last, now: Long): String = "Type ${last.type}, ${ago(last.at, now)}"

    fun ago(at: Long, now: Long): String {
        val hours = (now - at).coerceAtLeast(0) / 3_600_000.0
        return when {
            hours < 1 -> "just now"
            hours < 24 -> "${hours.roundToInt()} h ago"
            else -> (hours / 2.4).roundToInt().let { tenths -> if (tenths == 10) "1 day ago" else "${if (tenths % 10 == 0) "${tenths / 10}" else "${tenths / 10.0}"} days ago" }
        }
    }

    /** A time of day picked by hand. One that is still to come was yesterday's. */
    fun pick(hour: Int, minute: Int, now: Long, zone: ZoneId): Long {
        val today = Instant.ofEpochMilli(now).atZone(zone).withHour(hour).withMinute(minute).withSecond(0).withNano(0)
        return (if (today.toInstant().toEpochMilli() > now) today.minusDays(1) else today).toInstant().toEpochMilli()
    }

    fun body(row: JSONObject): JSONObject = JSONObject().put("bristol_type", row.getInt("type"))
        .put("logged_at", Instant.ofEpochMilli(row.getLong("logged")).toString()).put("client_id", row.getString("uid"))
        .put("tags", row.optJSONArray("tags") ?: JSONArray()).put("notes", row.optString("notes"))
}

/** The pee log on this phone: how many today, and when the last one was. */
data class Pee(val today: Int, val last: Long?) {
    /** "3 today, last 2 h ago" */
    fun said(now: Long): String = "$today today" + (last?.let { ", last " + Bowel.ago(it, now) } ?: "")

    companion object {
        const val KIND = "pee"

        /** [saved] is the dashboard's answer about its own day, and [waiting] are the taps it has not seen. */
        fun of(saved: JSONObject?, waiting: List<JSONObject>, day: String): Pee {
            val taps = waiting.filter { Tap.kind(it) == KIND }
            val told = if (saved?.optString("day") == day) saved.optInt("today") else 0
            val undone = waiting.count { Tap.kind(it) == Tap.UNDO && it.optString("of") == KIND && it.optBoolean("sent") && it.optString("date") == day }
            val last = saved?.optLong("last", 0)?.takeIf { it > 0 && undone == 0 }
            return Pee((told + taps.count { it.optString("date") == day } - undone).coerceAtLeast(0), (taps.map { it.getLong("logged") } + listOfNotNull(last)).maxOrNull())
        }

        fun fromAnswer(answer: JSONObject): JSONObject {
            val pee = answer.optJSONObject("pee") ?: JSONObject()
            val last = if (pee.isNull("last")) 0 else OffsetDateTime.parse(pee.getString("last")).toInstant().toEpochMilli()
            return JSONObject().put("day", answer.optString("today")).put("today", pee.optInt("today")).put("last", last)
        }
    }
}

/** Pee and meal taps. They go through the phone API like the lists do. */
object Tap {
    const val MEAL = "meal"
    const val UNDO = "undo"

    /** The kind the phone API knows it by, or blank for a row that does not go there. */
    fun kind(row: JSONObject): String = if (row.optString("kind") == Outbox.TAP) row.getJSONObject("body").getString("kind") else ""

    private fun row(body: JSONObject, now: Long, day: String): JSONObject =
        JSONObject().put("kind", Outbox.TAP).put("body", body.put("logged_at", Instant.ofEpochMilli(now).toString())).put("logged", now).put("date", day)

    fun pee(now: Long, day: String): JSONObject = row(JSONObject().put("kind", Pee.KIND), now, day)

    /** A recent meal again, or the words for a new one. */
    fun meal(line: Line, now: Long, day: String): JSONObject = row(
        JSONObject().put("kind", MEAL).apply { if (line.id > 0) put("id", line.id) else put("text", line.title) }, now, day,
    ).put("title", line.title)

    fun undo(tap: JSONObject, waits: Boolean): JSONObject = JSONObject().put("kind", Outbox.TAP)
        .put("body", JSONObject().put("kind", UNDO).put("tap", tap.getString("uid")))
        .put("of", kind(tap)).put("sent", !waits).put("date", tap.optString("date"))
}
