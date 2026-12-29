package com.lifedash.healthbridge

import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.content.pm.PackageInfo
import android.content.pm.PackageManager
import androidx.core.app.NotificationCompat
import androidx.core.app.NotificationManagerCompat
import androidx.core.content.FileProvider
import androidx.core.content.pm.PackageInfoCompat
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.ensureActive
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.coroutines.withContext
import org.json.JSONArray
import org.json.JSONException
import java.io.File
import java.io.IOException
import java.net.HttpURLConnection
import java.net.URL
import java.security.MessageDigest

/** The file arrived and is not one Android would install here. */
class UpdateRefused(message: String) : IOException(message)

/**
 * Looks for a newer build on the public GitHub releases page, downloads it, and hands it to
 * Android's installer. Android asks the person before it installs. No key is sent.
 */
object Updates {
    private const val NOTE = 7
    private const val CHANNEL = "updates"
    private const val EVERY_MS = 12 * 3_600_000L
    private const val RETRY_MS = 3_600_000L
    private const val MAX_BYTES = 150_000_000L
    private val busy = Mutex()

    internal var api = "https://api.github.com/repos/${BuildConfig.UPDATE_REPO}/releases?per_page=30"
    internal var files = "https://github.com/${BuildConfig.UPDATE_REPO}/releases/download/"

    /** Reads the releases page, at most twice a day unless asked. Returns a problem to show, or an empty string. */
    suspend fun check(context: Context, now: Boolean = false): String = withContext(Dispatchers.IO) {
        val state = PhoneState(context)
        val time = System.currentTimeMillis()
        if (!now && time < state.updateDue && state.updateDue - time <= EVERY_MS) return@withContext ""
        try {
            val answer = JSONArray(open(api, "application/vnd.github+json").let { connection ->
                try {
                    connection.inputStream.bufferedReader().use { it.readText() }
                } finally {
                    connection.disconnect()
                }
            })
            state.update = Release.newest(answer, BuildConfig.VERSION_CODE.toLong(), files)
            state.updateDue = time + EVERY_MS
            ""
        } catch (_: IOException) {
            state.updateDue = time + RETRY_MS
            context.getString(R.string.update_unreachable)
        } catch (_: JSONException) {
            state.updateDue = time + RETRY_MS
            context.getString(R.string.update_unreachable)
        }
    }

    /** The build found last time, unless it has been installed since. */
    fun waiting(context: Context): Release? = PhoneState(context).update?.takeIf { it.code > BuildConfig.VERSION_CODE }

    /** Downloads the build and checks that Android would accept it over this one. */
    suspend fun download(context: Context, release: Release, progress: (Int) -> Unit = {}): File = withContext(Dispatchers.IO) {
        busy.withLock {
            val folder = File(context.cacheDir, "updates").apply { mkdirs() }
            val apk = File(folder, "${release.code}.apk")
            folder.listFiles()?.filterNot { it == apk }?.forEach { it.delete() }
            if (!apk.exists()) {
                val part = File(folder, "${release.code}.part")
                val sum = fetch(release.url, part) { done ->
                    ensureActive()
                    progress(done)
                }
                if (release.sha256.isNotEmpty() && sum != release.sha256) {
                    part.delete()
                    throw UpdateRefused(context.getString(R.string.update_damaged))
                }
                if (!part.renameTo(apk)) throw UpdateRefused(context.getString(R.string.update_damaged))
            }
            val problem = refusal(context, apk, release)
            if (problem != 0) {
                apk.delete()
                throw UpdateRefused(context.getString(problem))
            }
            apk
        }
    }

    private fun fetch(url: String, to: File, progress: (Int) -> Unit): String {
        val connection = open(url, "application/octet-stream")
        try {
            val size = connection.contentLengthLong
            val sum = MessageDigest.getInstance("SHA-256")
            var done = 0L
            connection.inputStream.use { input ->
                to.outputStream().use { output ->
                    val buffer = ByteArray(64 * 1024)
                    while (true) {
                        val count = input.read(buffer)
                        if (count < 0) break
                        done += count
                        if (done > MAX_BYTES) throw IOException("The file is too large.")
                        sum.update(buffer, 0, count)
                        output.write(buffer, 0, count)
                        if (size > 0) progress((done * 100 / size).toInt())
                    }
                }
            }
            if (size > 0 && done != size) throw IOException("The download stopped early.")
            return sum.digest().joinToString("") { "%02x".format(it) }
        } finally {
            connection.disconnect()
        }
    }

    private fun open(url: String, accept: String): HttpURLConnection {
        val connection = URL(url).openConnection() as HttpURLConnection
        connection.connectTimeout = 10_000
        connection.readTimeout = 30_000
        connection.setRequestProperty("Accept", accept)
        // Android's own value names the phone model.
        connection.setRequestProperty("User-Agent", "life-dashboard-app")
        val code = connection.responseCode
        if (code != 200) {
            connection.disconnect()
            throw IOException("GitHub returned $code.")
        }
        return connection
    }

    /** Android refuses a build from another key with a message that does not say why. */
    private fun refusal(context: Context, apk: File, release: Release): Int {
        val manager = context.packageManager
        val next = manager.getPackageArchiveInfo(apk.path, PackageManager.GET_SIGNING_CERTIFICATES)
        return when {
            next == null || next.packageName != context.packageName -> R.string.update_damaged
            PackageInfoCompat.getLongVersionCode(next) != release.code -> R.string.update_damaged
            !sameKey(manager.getPackageInfo(context.packageName, PackageManager.GET_SIGNING_CERTIFICATES), next) -> R.string.update_other_key
            else -> 0
        }
    }

    private fun sameKey(mine: PackageInfo, next: PackageInfo): Boolean {
        fun keys(info: PackageInfo) = info.signingInfo?.apkContentsSigners.orEmpty().map { it.toCharsString() }.toSet()
        return keys(mine).isNotEmpty() && keys(mine) == keys(next)
    }

    fun installer(context: Context, apk: File): Intent =
        Intent(Intent.ACTION_VIEW)
            .setDataAndType(FileProvider.getUriForFile(context, "${context.packageName}.updates", apk), "application/vnd.android.package-archive")
            .addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)

    /** One notification for each new version. */
    fun tell(context: Context) {
        val release = waiting(context) ?: return
        val state = PhoneState(context)
        if (state.updateTold >= release.code || !Alarms.allowed(context)) return
        val name = context.getString(R.string.updates)
        context.getSystemService(NotificationManager::class.java)
            .createNotificationChannel(NotificationChannel(CHANNEL, name, NotificationManager.IMPORTANCE_LOW))
        val open = PendingIntent.getActivity(context, NOTE, Intent(context, MainActivity::class.java), PendingIntent.FLAG_IMMUTABLE)
        try {
            NotificationManagerCompat.from(context).notify(
                CHANNEL, NOTE,
                NotificationCompat.Builder(context, CHANNEL).setSmallIcon(R.drawable.ic_timer).setContentTitle(context.getString(R.string.update_ready, release.name))
                    .setContentText(context.getString(R.string.update_open)).setContentIntent(open).setAutoCancel(true).build(),
            )
            state.updateTold = release.code
        } catch (_: SecurityException) {
            // Notifications were turned off in between. The app still shows the card.
        }
    }

    fun canInstall(context: Context): Boolean = context.packageManager.canRequestPackageInstalls()
}
