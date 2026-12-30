package com.lifedash.healthbridge

import org.json.JSONArray
import org.json.JSONObject

/** One unread notification from the dashboard. A pushed one already sounded in the person's ntfy app. With an ask, an automation waits for a yes or a no. No Android classes, so a plain test can run it. */
data class Note(val id: Long, val title: String, val body: String, val href: String, val urgent: Boolean, val pushed: Boolean = false, val ask: Long = 0) {
    fun toJson(): JSONObject = JSONObject().put("id", id).put("title", title).put("body", body).put("href", href).put("urgent", urgent).put("pushed", pushed).put("ask_id", ask)

    /** Where a tap goes. Only a page of this dashboard, never another address. */
    fun address(baseUrl: String): String =
        if (href.startsWith("/") && !href.startsWith("//") && '\\' !in href) baseUrl + href else baseUrl

    companion object {
        /** The unread rows of the dashboard's answer (NotificationService::present), newest first. */
        fun fromAnswer(answer: JSONObject): List<Note> = rows(answer.getJSONArray("notifications")).filter { !it.getBoolean("read") }.map(::one)

        fun fromSaved(saved: JSONArray): List<Note> = rows(saved).map(::one)

        /** The newest number in the answer, read or not. */
        fun newest(answer: JSONObject): Long = rows(answer.getJSONArray("notifications")).maxOfOrNull { it.getLong("id") } ?: 0

        private fun one(row: JSONObject) = Note(
            row.getLong("id"), row.getString("title"), row.optString("body"),
            if (row.isNull("href")) "" else row.optString("href"), row.optBoolean("urgent"), row.optBoolean("pushed"), row.optLong("ask_id"),
        )

        private fun rows(list: JSONArray): List<JSONObject> = (0 until list.length()).map { list.getJSONObject(it) }
    }
}
