package com.lifedash.healthbridge

import org.json.JSONArray
import org.json.JSONObject
import java.time.LocalDate
import java.time.format.DateTimeFormatter
import java.util.Locale

/** One open todo or one thing to buy. It has no number until the dashboard has saved it. */
data class Line(val id: Long, val title: String, val extra: String) {
    fun toJson(): JSONObject = JSONObject().put("id", id).put("title", title).put("extra", extra)
}

/** The two lists on the phone, with the taps the dashboard has not seen. No Android classes, so a plain test can run it. */
object Lists {
    const val TODO = "todo"
    const val SHOPPING = "shopping"
    const val NOTE = "note"

    /** Recent meals, to log again. */
    const val MEALS = "meals"

    /** What the dashboard's phone API calls a check on each list. */
    private val CHECKS = mapOf(TODO to "todo_done", SHOPPING to "shopping_check")

    /** The answer of GET /phone, as it is kept here: a list of lines for each name. */
    fun fromAnswer(answer: JSONObject): JSONObject {
        val today = answer.optString("today")
        return JSONObject()
            .put(TODO, lines(answer.getJSONArray("todos")) { due(if (it.isNull("due")) "" else it.optString("due"), today) })
            .put(SHOPPING, lines(answer.getJSONArray("shopping")) { it.optString("list") })
            .put(MEALS, lines(answer.optJSONArray("meals") ?: JSONArray()) { "" })
            .put(Pee.KIND, Pee.fromAnswer(answer))
    }

    private fun lines(rows: JSONArray, extra: (JSONObject) -> String): JSONArray = JSONArray(
        (0 until rows.length()).map { rows.getJSONObject(it) }.map { Line(it.getLong("id"), it.getString("title"), extra(it)).toJson() },
    )

    fun of(saved: JSONObject?, waiting: List<JSONObject>, which: String): List<Line> {
        val rows = saved?.optJSONArray(which) ?: JSONArray()
        val lines = (0 until rows.length()).map { rows.getJSONObject(it) }.map { Line(it.getLong("id"), it.getString("title"), it.optString("extra")) }
        return waiting.fold(lines) { now, row -> if (row.optString("kind") == Outbox.TAP) after(now, row, which) else now }
    }

    /** The saved lists once the dashboard has taken this tap, until the next read. */
    fun taken(saved: JSONObject?, row: JSONObject): JSONObject? = saved?.let { old ->
        JSONObject(old.toString()).also { new ->
            CHECKS.keys.forEach { new.put(it, JSONArray(of(old, listOf(row), it).map(Line::toJson))) }
            val day = row.optString("date")
            if (Tap.kind(row) == Pee.KIND || row.optString("of") == Pee.KIND) {
                val pee = Pee.of(old.optJSONObject(Pee.KIND), listOf(row), day)
                new.put(Pee.KIND, JSONObject().put("day", day).put("today", pee.today).put("last", pee.last ?: 0))
            }
        }
    }

    private fun after(lines: List<Line>, row: JSONObject, which: String): List<Line> {
        val body = row.getJSONObject("body")
        return when (body.getString("kind")) {
            which -> listOf(Line(0, body.getString("text"), "")) + lines
            CHECKS[which] -> {
                val rest = lines.filterNot { it.id == body.getLong("id") }
                if (body.optBoolean("done", true)) rest else listOf(Line(body.getLong("id"), row.optString("title"), row.optString("extra"))) + rest
            }
            else -> lines
        }
    }

    fun add(which: String, text: String): JSONObject = JSONObject().put("kind", Outbox.TAP).put("body", JSONObject().put("kind", which).put("text", text))

    /** A check, or with done false the undo of one. The title stays with it, to put the line back. */
    fun check(which: String, line: Line, done: Boolean): JSONObject = JSONObject().put("kind", Outbox.TAP)
        .put("body", JSONObject().put("kind", CHECKS.getValue(which)).put("id", line.id).put("done", done))
        .put("which", which).put("title", line.title).put("extra", line.extra)

    /** Shared text can be a whole shopping list. Each line of it is a thing of its own. */
    fun things(text: String): List<String> =
        text.lines().map { it.trim().removePrefix("- ").removePrefix("• ").removePrefix("* ").trim() }.filter { it.isNotEmpty() }.map { it.take(200) }.take(40)

    /** A page is shared as its address, with its name beside it. */
    fun shared(subject: String?, text: String?): String {
        val words = text.orEmpty().trim()
        val name = subject.orEmpty().trim()
        return if (name.isEmpty() || name in words) words else listOf(name, words).filter { it.isNotEmpty() }.joinToString("\n")
    }

    private fun due(due: String, today: String): String = when {
        due.isEmpty() -> ""
        due < today -> "Overdue"
        due == today -> "Today"
        else -> try {
            LocalDate.parse(due).format(DateTimeFormatter.ofPattern("MMM d", Locale.US))
        } catch (_: java.time.format.DateTimeParseException) {
            due
        }
    }
}
