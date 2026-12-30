package com.lifedash.healthbridge

import org.json.JSONException
import org.json.JSONObject
import java.io.IOException
import java.net.HttpURLConnection
import java.net.URL
import java.net.URLEncoder

/** The dashboard answered, and the answer was no. */
class ApiException(val code: Int, message: String) : IOException(message)

/** Everything the phone logs and shows, over the same address and token as the health sync. */
class DashboardApi(private val store: SettingsStore) {
    fun get(path: String): JSONObject = call("GET", path, null)

    /** The dashboard holds this one until something is new, for up to 80 seconds. opened gets the connection, so it can be cut. */
    fun live(mark: String, opened: (HttpURLConnection) -> Unit): JSONObject =
        call("GET", "/phone/live?mark=" + URLEncoder.encode(mark, "UTF-8"), null, 100_000, opened)

    fun post(path: String, body: JSONObject): JSONObject = call("POST", path, body)

    /** Runs an automation. The dashboard answers when its steps are done, or when it waits for something. */
    fun run(id: Long, uid: String, sure: Boolean): JSONObject =
        call("POST", "/phone/run", JSONObject().put("id", id).put("client_id", uid).put("sure", sure), 45_000)

    private fun call(method: String, path: String, body: JSONObject?, wait: Int = 15_000, opened: (HttpURLConnection) -> Unit = {}): JSONObject {
        val connection = URL(store.baseUrl + "/api/v1" + path).openConnection() as HttpURLConnection
        try {
            connection.requestMethod = method
            connection.connectTimeout = 10_000
            connection.readTimeout = wait
            opened(connection)
            connection.instanceFollowRedirects = false
            connection.setRequestProperty("Authorization", "Bearer ${store.token}")
            connection.setRequestProperty("Accept", "application/json")
            if (store.accessClientId.isNotBlank() && store.accessClientSecret.isNotBlank()) {
                connection.setRequestProperty("CF-Access-Client-Id", store.accessClientId)
                connection.setRequestProperty("CF-Access-Client-Secret", store.accessClientSecret)
            }
            if (body != null) {
                connection.doOutput = true
                connection.setRequestProperty("Content-Type", "application/json; charset=utf-8")
                connection.outputStream.use { it.write(body.toString().toByteArray(Charsets.UTF_8)) }
            }
            val code = connection.responseCode
            val stream = if (code in 200..299) connection.inputStream else connection.errorStream
            val text = stream?.bufferedReader()?.use { it.readText() }.orEmpty()
            if (code !in 200..299) {
                throw ApiException(code, refusal(code, path, text))
            }
            return try {
                JSONObject(text)
            } catch (_: JSONException) {
                throw ApiException(502, "The dashboard sent something that is not JSON.")
            }
        } finally {
            connection.disconnect()
        }
    }

    private fun refusal(code: Int, path: String, text: String): String {
        val area = path.trimStart('/').split('/', '?').let { parts -> if (parts[0] == "health") parts.take(2) else parts.take(1) }.joinToString("/")
        return when (code) {
            in 300..399 -> "The dashboard sent a sign-in page. If Cloudflare Access is in front, let /api/v1/$area through."
            401 -> "The token was refused. Make a new one on Settings, Health."
            403 -> "This token cannot use $area. Make a new one on Settings, Health."
            else -> try {
                JSONObject(text).optString("error").ifBlank { "The dashboard returned $code." }
            } catch (_: JSONException) {
                "The dashboard returned $code."
            }
        }
    }
}
