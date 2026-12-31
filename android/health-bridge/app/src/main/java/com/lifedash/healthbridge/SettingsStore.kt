package com.lifedash.healthbridge

import android.content.Context
import android.content.SharedPreferences
import androidx.security.crypto.EncryptedSharedPreferences
import androidx.security.crypto.MasterKeys
import java.net.URI

class SettingsStore(context: Context) {
    private val prefs: SharedPreferences = EncryptedSharedPreferences.create(
        "health_bridge",
        MasterKeys.getOrCreate(MasterKeys.AES256_GCM_SPEC),
        context,
        EncryptedSharedPreferences.PrefKeyEncryptionScheme.AES256_SIV,
        EncryptedSharedPreferences.PrefValueEncryptionScheme.AES256_GCM,
    )

    var baseUrl: String
        get() = prefs.getString(KEY_URL, "").orEmpty()
        set(value) = prefs.edit().putString(KEY_URL, value.trim().trimEnd('/')).apply()

    var token: String
        get() = prefs.getString(KEY_TOKEN, "").orEmpty()
        set(value) = prefs.edit().putString(KEY_TOKEN, value.trim()).apply()

    var accessClientId: String
        get() = prefs.getString(KEY_ACCESS_ID, "").orEmpty()
        set(value) = prefs.edit().putString(KEY_ACCESS_ID, value.trim()).apply()

    var accessClientSecret: String
        get() = prefs.getString(KEY_ACCESS_SECRET, "").orEmpty()
        set(value) = prefs.edit().putString(KEY_ACCESS_SECRET, value.trim()).apply()

    var intervalMinutes: Int
        get() = prefs.getInt(KEY_INTERVAL, 60)
        set(value) = prefs.edit().putInt(KEY_INTERVAL, value.coerceIn(15, 720)).apply()

    var changesToken: String?
        get() = prefs.getString(KEY_CHANGES, null)
        set(value) {
            if (value == null) prefs.edit().remove(KEY_CHANGES).apply()
            else prefs.edit().putString(KEY_CHANGES, value).apply()
        }

    var changesTypes: String
        get() = prefs.getString(KEY_CHANGES_TYPES, "").orEmpty()
        set(value) = prefs.edit().putString(KEY_CHANGES_TYPES, value).apply()

    fun remember(result: String, counts: String, note: String = "") {
        prefs.edit()
            .putString(KEY_RESULT, result)
            .putString(KEY_COUNTS, counts)
            .putString(KEY_NOTE, note)
            .putLong(KEY_AT, System.currentTimeMillis())
            .apply()
    }

    fun statusText(): String {
        val at = prefs.getLong(KEY_AT, 0L)
        val whenText = if (at == 0L) "Never synced" else "Last sync ${java.text.DateFormat.getDateTimeInstance().format(at)}"
        val result = prefs.getString(KEY_RESULT, "No result yet").orEmpty()
        return listOf(whenText, result).filter { it.isNotBlank() }.joinToString("\n")
    }

    /** What the last sync sent of each kind. It is shown only when asked for. */
    fun logText(): String = (SyncLog.lines(prefs.getString(KEY_COUNTS, "").orEmpty()) + prefs.getString(KEY_NOTE, "").orEmpty()).filter { it.isNotBlank() }.joinToString("\n")

    companion object {
        fun normalizedHttps(raw: String): String? {
            val text = raw.trim().trimEnd('/')
            if (!text.startsWith("https://")) {
                return null
            }
            val host = try {
                URI(text).host
            } catch (_: Exception) {
                return null
            }
            if (host.isNullOrBlank()) {
                return null
            }
            return text
        }

        private const val KEY_URL = "base_url"
        private const val KEY_TOKEN = "token"
        private const val KEY_ACCESS_ID = "access_client_id"
        private const val KEY_ACCESS_SECRET = "access_client_secret"
        private const val KEY_INTERVAL = "interval_minutes"
        private const val KEY_CHANGES = "changes_token"
        private const val KEY_CHANGES_TYPES = "changes_types"
        private const val KEY_RESULT = "last_result"
        private const val KEY_COUNTS = "last_counts"
        private const val KEY_NOTE = "last_note"
        private const val KEY_AT = "last_at"
    }
}
