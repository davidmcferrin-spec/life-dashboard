package com.lifedash.healthbridge

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.app.Service
import android.content.Context
import android.content.Intent
import android.content.pm.ServiceInfo
import android.net.ConnectivityManager
import android.net.Network
import android.os.Build
import android.os.IBinder
import android.os.PowerManager
import android.os.SystemClock
import androidx.core.app.NotificationCompat
import androidx.core.app.ServiceCompat
import androidx.core.content.ContextCompat
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import kotlinx.coroutines.withTimeoutOrNull
import org.json.JSONException
import java.io.IOException
import java.net.HttpURLConnection

/**
 * Alerts within seconds, when the person turned that on. The phone asks the dashboard whether anything is new, and the
 * dashboard holds the question until something is. The look every 10 minutes stays, and starts this again if it stopped.
 */
object Live {
    enum class Link { WAITING, OPEN, OLD }

    /** What the open connection is now, for the settings page. */
    @Volatile
    var link = Link.WAITING
        internal set

    /** The dashboard answers within 80 seconds. More than two missed answers is a dead connection. */
    const val QUIET_MS = 3 * 60_000L
    private const val LONGEST_MS = 5 * 60_000L
    private const val REFUSED_MS = 15 * 60_000L

    /** How long to wait after a try that failed. A refusal is not going to change in seconds. */
    fun pause(code: Int?, fails: Int): Long =
        if (code != null && code in 400..499) REFUSED_MS else (5_000L shl (fails - 1).coerceIn(0, 6)).coerceAtMost(LONGEST_MS)

    fun wanted(context: Context): Boolean {
        val store = SettingsStore(context)
        return PhoneState(context).live && store.baseUrl.isNotBlank() && store.token.isNotBlank()
    }

    fun start(context: Context) {
        if (!wanted(context)) return
        try {
            ContextCompat.startForegroundService(context, Intent(context, LiveService::class.java))
        } catch (_: IllegalStateException) {
            // Android does not let a closed app start this unless battery saving is off for it. The next look tries again.
        }
    }

    fun stop(context: Context) {
        context.stopService(Intent(context, LiveService::class.java))
    }
}

class LiveService : Service() {
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.IO)
    private val retry = Channel<Unit>(Channel.CONFLATED)
    private val wake by lazy {
        getSystemService(PowerManager::class.java).newWakeLock(PowerManager.PARTIAL_WAKE_LOCK, "lifedash:live").apply { setReferenceCounted(false) }
    }
    private var watcher: ConnectivityManager.NetworkCallback? = null
    private var running = false

    @Volatile
    private var open: HttpURLConnection? = null

    @Volatile
    private var heard = 0L

    override fun onBind(intent: Intent?): IBinder? = null

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        try {
            val type = if (Build.VERSION.SDK_INT >= 34) ServiceInfo.FOREGROUND_SERVICE_TYPE_SPECIAL_USE else 0
            ServiceCompat.startForeground(this, NOTE, note(), type)
        } catch (_: IllegalStateException) {
            stopSelf()
            return START_NOT_STICKY
        }
        if (!Live.wanted(this)) {
            stopSelf()
            return START_NOT_STICKY
        }
        if (!running) {
            running = true
            heard = SystemClock.elapsedRealtime()
            watchNetwork()
            scope.launch { listen() }
        } else if (SystemClock.elapsedRealtime() - heard > Live.QUIET_MS) {
            again()
        }
        return START_STICKY
    }

    override fun onDestroy() {
        watcher?.let { getSystemService(ConnectivityManager::class.java).unregisterNetworkCallback(it) }
        scope.cancel()
        cut()
        if (wake.isHeld) wake.release()
        Live.link = Live.Link.WAITING
        super.onDestroy()
    }

    private suspend fun listen() {
        val api = DashboardApi(SettingsStore(this))
        var mark = ""
        var fails = 0
        while (true) {
            var code: Int? = null
            val answer = try {
                api.live(mark) { open = it }
            } catch (error: IOException) {
                code = (error as? ApiException)?.code
                null
            } catch (_: JSONException) {
                null
            } finally {
                open = null
            }
            // Long enough to act on the answer and to ask again. The phone may sleep while it waits.
            wake.acquire(ASK_MS)
            heard = SystemClock.elapsedRealtime()
            val next = answer?.optString("mark").orEmpty()
            if (next.isEmpty()) {
                fails++
                show(if (code == 404) Live.Link.OLD else if (fails > 1) Live.Link.WAITING else Live.link)
                withTimeoutOrNull(Live.pause(code, fails)) { retry.receive() }
                continue
            }
            fails = 0
            show(Live.Link.OPEN)
            if (next != mark) {
                wake.acquire(READ_MS)
                read()
                wake.acquire(ASK_MS)
                mark = next
                // Many changes at once are one read.
                delay(1_000)
            }
        }
    }

    /** What cannot be read now is read by the look every 10 minutes. */
    private suspend fun read() {
        repeat(TRIES) { turn ->
            if (turn > 0) delay(3_000)
            try {
                if (Dash.refresh(this).isEmpty()) return
            } catch (stopped: CancellationException) {
                throw stopped
            } catch (_: RuntimeException) {
                return
            }
        }
    }

    /** A connection does not move from Wi-Fi to mobile data. Android tells of the change at once, and a dead one says nothing. */
    private fun watchNetwork() {
        val seen = object : ConnectivityManager.NetworkCallback() {
            private var last: Network? = null

            override fun onAvailable(network: Network) {
                val moved = last != network
                last = network
                if (moved) again()
            }

            override fun onLost(network: Network) {
                last = null
                cut()
            }
        }
        watcher = seen
        getSystemService(ConnectivityManager::class.java).registerDefaultNetworkCallback(seen)
    }

    private fun again() {
        retry.trySend(Unit)
        cut()
    }

    private fun cut() {
        val old = open ?: return
        // Closing a connection can touch the network, which Android refuses on the main thread.
        Thread { runCatching { old.disconnect() } }.start()
    }

    private fun show(link: Live.Link) {
        if (link == Live.link) return
        Live.link = link
        getSystemService(NotificationManager::class.java).notify(NOTE, note())
    }

    private fun note(): Notification {
        val channel = NotificationChannel(CHANNEL, getString(R.string.live_channel), NotificationManager.IMPORTANCE_LOW)
        channel.setShowBadge(false)
        getSystemService(NotificationManager::class.java).createNotificationChannel(channel)
        return NotificationCompat.Builder(this, CHANNEL)
            .setSmallIcon(R.drawable.ic_bell)
            .setColor(ContextCompat.getColor(this, R.color.accent))
            .setContentTitle(getString(said(Live.link)))
            .setPriority(NotificationCompat.PRIORITY_LOW)
            .setOngoing(true)
            .setShowWhen(false)
            .setContentIntent(PendingIntent.getActivity(this, 0, Intent(this, SettingsActivity::class.java), PendingIntent.FLAG_IMMUTABLE))
            .build()
    }

    companion object {
        const val NOTE = 8
        private const val CHANNEL = "dash_live"
        private const val TRIES = 3
        private const val ASK_MS = 5_000L
        private const val READ_MS = 60_000L

        fun said(link: Live.Link): Int = when (link) {
            Live.Link.OPEN -> R.string.live_open
            Live.Link.WAITING -> R.string.live_waiting
            Live.Link.OLD -> R.string.live_old
        }
    }
}
