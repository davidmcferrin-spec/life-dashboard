package com.lifedash.healthbridge

import org.json.JSONArray
import org.json.JSONObject

/**
 * Taps the dashboard has not confirmed yet, oldest first. A tap leaves only when the
 * dashboard has taken it or refused it, so a lost connection never loses water.
 */
class Outbox(private val rows: JSONArray) {
    val size: Int get() = rows.length()

    fun items(): List<JSONObject> = (0 until rows.length()).map { rows.getJSONObject(it) }

    /** Water waiting for one day, shown on top of the dashboard's total. A drink that counts, or one taken back, is part of it. */
    fun waterFor(day: String): Int = items().filter { it.optString("date") == day }.sumOf { it.optInt("ml") }

    fun without(uid: String): Outbox = without(setOf(uid))

    fun without(uids: Set<String>): Outbox = Outbox(JSONArray(items().filter { it.getString("uid") !in uids }))

    /** Where the phone was. These go out together, and the oldest leave when nobody has taken them for long. */
    fun places(): List<JSONObject> = items().filter { it.getString("kind") == PLACE }.take(PLACES_SENT)

    fun roomForPlace(): Outbox = items().filter { it.getString("kind") == PLACE }.dropLast(PLACES_KEPT - 1)
        .let { old -> without(old.map { it.getString("uid") }.toSet()) }

    fun plus(row: JSONObject): Outbox = Outbox(JSONArray(items() + row))

    /** Actions tapped before the dashboard gave the timer its number. */
    fun named(key: String, id: Long): Outbox = Outbox(
        JSONArray(items().map { if (it.getString("kind") == ACTION && it.getString("key") == key) JSONObject(it.toString()).put("id", id) else it })
    )

    /** A pause or a stop from long ago could hit a timer that was started again since. */
    fun fresh(now: Long): Outbox = Outbox(JSONArray(items().filter { it.getString("kind") != ACTION || now - it.getLong("at") < ACTION_LIFE_MS }))

    fun toJson(): JSONArray = rows

    companion object {
        const val WATER = "water"
        const val NEW_TIMER = "new_timer"
        const val ACTION = "action"
        const val READ = "read"
        /** A yes or a no to what an automation asks. */
        const val ANSWER = "answer"
        const val DRINK = "drink"
        const val BOWEL = "bowel"
        const val UNDO = "undo"
        /** An entry for the phone API: a todo, something to buy, a check, or a share. */
        const val TAP = "tap"
        const val PLACE = "place"
        private const val PLACES_SENT = 100
        private const val PLACES_KEPT = 400
        private val NEWER = setOf(DRINK, BOWEL, UNDO, TAP, PLACE)
        private const val ACTION_LIFE_MS = 10 * 60_000L

        /** A refusal that will be the same next time. Anything else is worth another try. */
        fun final(code: Int): Boolean = code in 400..499 && code !in setOf(401, 403, 408, 425, 429)

        /**
         * AG1, coffee, bowel entries, lists, shares, and places need a newer dashboard than water does, and their own path through
         * Cloudflare Access. One that has no way in yet is kept, and the taps behind it still go out.
         */
        fun waits(kind: String, code: Int): Boolean = kind in NEWER && (code in 300..399 || code == 403 || code == 404)
    }
}
