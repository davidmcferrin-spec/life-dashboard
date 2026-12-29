package com.lifedash.healthbridge

import org.json.JSONArray

/** One build of this app on GitHub. The tag holds the version: health-bridge-v2.1.0-57. */
data class Release(val name: String, val code: Long, val url: String, val sha256: String) {
    companion object {
        private val TAG = Regex("health-bridge-v(\\d+(?:\\.\\d+)*)-(\\d{1,9})")
        private val DIGEST = Regex("sha256:([0-9a-f]{64})")

        /** The newest build above this version. A file that is not on this repository's release page is left out. */
        fun newest(answer: JSONArray, installed: Long, files: String): Release? =
            (0 until answer.length()).mapNotNull { read(answer.optJSONObject(it) ?: return@mapNotNull null, files) }
                .filter { it.code > installed }.maxByOrNull { it.code }

        private fun read(row: org.json.JSONObject, files: String): Release? {
            if (row.optBoolean("draft") || row.optBoolean("prerelease")) return null
            val (name, code) = TAG.matchEntire(row.optString("tag_name"))?.destructured ?: return null
            val assets = row.optJSONArray("assets") ?: return null
            val apk = (0 until assets.length()).mapNotNull { assets.optJSONObject(it) }.firstOrNull {
                it.optString("name").endsWith(".apk") && it.optString("browser_download_url").startsWith(files)
            } ?: return null
            // GitHub works this out itself. An older release may not have one.
            val digest = DIGEST.matchEntire(apk.optString("digest"))?.groupValues?.get(1).orEmpty()
            return Release(name, code.toLong(), apk.getString("browser_download_url"), digest)
        }
    }
}
