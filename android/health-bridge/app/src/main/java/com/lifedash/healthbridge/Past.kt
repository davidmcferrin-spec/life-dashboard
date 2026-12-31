package com.lifedash.healthbridge

import org.json.JSONArray
import org.json.JSONObject
import java.time.LocalDate
import java.time.temporal.ChronoUnit

/**
 * How far loading the older health data has come. It goes back one month at a time, the newest first, so what
 * matters most is there first and a stop loses nothing. No Android classes here, so unit tests can run it.
 */
data class Past(
    val state: String = IDLE,
    /** The day it began before, and the day it goes on before. */
    val top: LocalDate = NO_DAY,
    val next: LocalDate = NO_DAY,
    /** The first day that each kind of record has. Null until Health Connect was asked. */
    val firsts: Map<String, LocalDate>? = null,
    /** Go no further back than this. Null goes as far as there is anything. */
    val floor: LocalDate? = null,
    val sent: Int = 0,
    val tries: Int = 0,
    /** Kinds that Health Connect would not read, and records that the dashboard would not take. */
    val missed: Set<String> = emptySet(),
    val refused: Int = 0,
    /** The earliest day loaded by any run. */
    val reached: LocalDate? = null,
    val why: String = "",
) {
    /** The first day to load, or null when there is nothing older or nobody has asked yet. */
    val from: LocalDate?
        get() = firsts?.values?.minOrNull()?.let { if (floor != null && floor > it) floor else it }?.takeIf { it < top }

    /** The month, or the part of one, to load now. The end is not in it. Null when all of it is loaded. */
    fun part(): Pair<LocalDate, LocalDate>? {
        val first = from ?: return null
        if (next <= first) return null
        return maxOf(first, next.minusDays(1).withDayOfMonth(1)) to next
    }

    /** Only the kinds with something before the end of this part are worth a read. */
    fun kinds(before: LocalDate): Set<String> = firsts.orEmpty().filterValues { it < before }.keys

    fun percent(): Int {
        val first = from ?: return 0
        val all = ChronoUnit.DAYS.between(first, top)
        return if (all <= 0) 100 else (ChronoUnit.DAYS.between(next, top) * 100 / all).toInt().coerceIn(0, 100)
    }

    fun loaded(from: LocalDate, records: Int, turnedAway: Int, failed: Set<String>, dropped: Set<String>): Past = copy(
        next = from, sent = sent + records, refused = refused + turnedAway, tries = 0, why = "",
        missed = missed + failed, firsts = firsts.orEmpty() - dropped,
        reached = if (records > 0) listOfNotNull(reached, from).min() else reached,
    )

    /** A try that failed. After the last one it waits for the person. */
    fun failed(reason: String): Past = if (tries + 1 >= TRIES) copy(state = PAUSED, tries = 0, why = reason) else copy(tries = tries + 1, why = reason)

    val lastTry: Boolean get() = tries + 1 >= TRIES

    /** Records from before the last 30 days changed. A run that is on its way takes them along. */
    fun again(oldest: LocalDate, newest: LocalDate): Past {
        val after = newest.plusDays(1)
        return when (state) {
            RUNNING, PAUSED, STOPPED -> copy(top = maxOf(top, after), next = maxOf(next, after), floor = floor?.let { minOf(it, oldest) }, firsts = null)
            else -> Past(RUNNING, after, after, floor = oldest, reached = reached)
        }
    }

    fun toJson(): JSONObject = JSONObject().put("state", state).put("top", top.toString()).put("next", next.toString())
        .put("firsts", firsts?.let { all -> JSONObject().also { out -> all.forEach { (kind, day) -> out.put(kind, day.toString()) } } })
        .put("floor", floor?.toString()).put("sent", sent).put("tries", tries).put("missed", JSONArray(missed.toList())).put("refused", refused)
        .put("reached", reached?.toString()).put("why", why)

    companion object {
        const val IDLE = "idle"
        const val RUNNING = "running"
        const val PAUSED = "paused"
        const val STOPPED = "stopped"
        const val DONE = "done"

        /** LocalDate.EPOCH is not on phones before Android 14. */
        private val NO_DAY: LocalDate = LocalDate.ofEpochDay(0)

        /** The normal sync covers this many days. */
        const val RECENT = 30L
        private const val TRIES = 5

        fun start(today: LocalDate, reached: LocalDate?): Past = today.minusDays(RECENT - 1).let { Past(RUNNING, it, it, reached = reached) }

        fun fromJson(from: JSONObject): Past = Past(
            from.optString("state", IDLE), day(from, "top") ?: NO_DAY, day(from, "next") ?: NO_DAY,
            from.optJSONObject("firsts")?.let { all -> all.keys().asSequence().associateWith { LocalDate.parse(all.getString(it)) } },
            day(from, "floor"), from.optInt("sent"), from.optInt("tries"),
            from.optJSONArray("missed")?.let { all -> (0 until all.length()).map { all.getString(it) }.toSet() }.orEmpty(),
            from.optInt("refused"), day(from, "reached"), from.optString("why"),
        )

        private fun day(from: JSONObject, key: String): LocalDate? = from.optString(key).takeIf { it.isNotEmpty() && it != "null" }?.let(LocalDate::parse)
    }
}

/** What the last sync sent, in words. */
object SyncLog {
    private val NAMES = mapOf(
        "steps_day" to "Daily steps", "steps_bucket" to "Hourly steps", "resting_hr" to "Resting heart rate", "bmr" to "BMR", "hrv" to "HRV", "vo2_max" to "VO2 max",
        "oxygen_sat" to "Blood oxygen", "resp_rate" to "Respiratory rate", "body_temp" to "Body temperature", "skin_temp" to "Skin temperature", "basal_temp" to "Basal temperature",
        "active_kcal" to "Active calories", "total_kcal" to "Total calories", "cycle_rpm" to "Cycling cadence", "glucose" to "Blood glucose", "wheelchair" to "Wheelchair pushes",
    )

    fun name(kind: String): String = NAMES[kind] ?: kind.replace('_', ' ').replaceFirstChar { it.uppercase() }

    /** The dashboard's counts, one on each line, without the kinds that had nothing. */
    fun lines(counts: String): List<String> {
        val all = try {
            JSONObject(counts)
        } catch (_: org.json.JSONException) {
            return listOf(counts).filter { it.isNotBlank() }
        }
        return all.keys().asSequence().filter { all.optInt(it) > 0 }.map { name(it) to all.optInt(it) }.sortedBy { it.first }.map { "${it.first}: ${it.second}" }.toList()
    }
}
