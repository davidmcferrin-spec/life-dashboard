package com.lifedash.healthbridge

import android.Manifest
import android.app.AlarmManager
import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.media.AudioAttributes
import android.net.Uri
import android.os.Build
import androidx.core.app.NotificationCompat
import androidx.core.app.NotificationManagerCompat
import androidx.core.content.ContextCompat
import java.text.DateFormat

/** Rings a finished timer on this phone, on time, with the app closed. */
object Alarms {
    const val RING = "com.lifedash.healthbridge.RING"
    const val SETTLE = "com.lifedash.healthbridge.SETTLE"
    const val ACT = "com.lifedash.healthbridge.ACT"
    const val KEY = "key"
    const val ACTION = "action"

    private val tones = mapOf("chime" to R.raw.chime, "bell" to R.raw.bell, "builtin" to R.raw.beep)
    private val names = mapOf("chime" to R.string.tone_chime, "bell" to R.string.tone_bell, "builtin" to R.string.tone_beep, "none" to R.string.tone_none)

    /** One alarm per running timer. The rest are cleared. */
    fun sync(context: Context) {
        val app = context.applicationContext
        val state = PhoneState(app)
        val now = System.currentTimeMillis()
        val manager = app.getSystemService(AlarmManager::class.java)
        // A silent one still gets an alarm, so the widget changes when it ends.
        val running = state.timers.filter { it.state == DashTimer.RUNNING && (it.endsAt ?: 0) > now }
        val keys = running.map { it.key }.toSet()
        for (gone in state.scheduled - keys) {
            manager.cancel(broadcast(app, RING, gone))
        }
        for (timer in running) {
            val at = timer.endsAt ?: continue
            val pending = broadcast(app, RING, timer.key)
            if (Build.VERSION.SDK_INT < 31 || manager.canScheduleExactAlarms()) {
                manager.setExactAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, at, pending)
            } else {
                manager.setAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, at, pending)
            }
        }
        state.scheduled = keys
        // One that ended before this phone heard of it, but is still ringing.
        state.timers.filter { it.ringPhone && it.ringingAt(now) }.forEach { ring(app, it) }
        // Dismissed or snoozed somewhere else.
        val finished = state.timers.filter { it.stateAt(now) == DashTimer.DONE }.map { it.key }.toSet()
        app.getSystemService(NotificationManager::class.java).activeNotifications
            .filter { it.tag != null && it.tag != Notes.TAG && it.tag !in finished }
            .forEach { quiet(app, it.tag) }
    }

    fun ring(context: Context, timer: DashTimer) {
        val finish = timer.finishTime() ?: return
        val state = PhoneState(context)
        if (!state.claimRing(timer.key, finish) || !allowed(context)) return
        show(context, timer, finish, loud = true)
        Dash.followRing(context)
        val manager = context.getSystemService(AlarmManager::class.java)
        manager.setAndAllowWhileIdle(
            AlarmManager.RTC_WAKEUP,
            System.currentTimeMillis() + timer.ringSeconds * 1000L,
            broadcast(context, SETTLE, timer.key),
        )
    }

    /** The sound stops after the timer's ring time. The notification stays until it is dismissed. */
    fun settle(context: Context, key: String) {
        val timer = PhoneState(context).timers.firstOrNull { it.key == key } ?: return
        val finish = timer.finishTime() ?: return
        val shown = context.getSystemService(NotificationManager::class.java).activeNotifications.any { it.tag == key }
        if (shown && allowed(context)) {
            NotificationManagerCompat.from(context).cancel(key, NOTE)
            show(context, timer, finish, loud = false)
        }
    }

    fun quiet(context: Context, key: String) {
        NotificationManagerCompat.from(context).cancel(key, NOTE)
        context.getSystemService(AlarmManager::class.java).cancel(broadcast(context, SETTLE, key))
    }

    fun allowed(context: Context): Boolean = Build.VERSION.SDK_INT < 33 ||
        ContextCompat.checkSelfPermission(context, Manifest.permission.POST_NOTIFICATIONS) == PackageManager.PERMISSION_GRANTED

    @android.annotation.SuppressLint("MissingPermission")
    private fun show(context: Context, timer: DashTimer, finish: Long, loud: Boolean) {
        val tone = if (loud) (if (timer.sound in names) timer.sound else "chime") else "none"
        val open = PendingIntent.getActivity(
            context, 0, Intent(context, MainActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_CLEAR_TOP), PendingIntent.FLAG_IMMUTABLE,
        )
        val note = NotificationCompat.Builder(context, channel(context, tone))
            .setSmallIcon(R.drawable.ic_timer)
            .setColor(ContextCompat.getColor(context, R.color.accent))
            .setContentTitle(context.getString(R.string.timer_finished, timer.name))
            .setContentText(context.getString(R.string.timer_finished_at, DateFormat.getTimeInstance(DateFormat.SHORT).format(finish)))
            .setCategory(NotificationCompat.CATEGORY_ALARM)
            .setPriority(if (loud) NotificationCompat.PRIORITY_MAX else NotificationCompat.PRIORITY_LOW)
            .setVisibility(NotificationCompat.VISIBILITY_PUBLIC)
            .setContentIntent(open)
            .setOngoing(loud)
            .setDeleteIntent(broadcast(context, ACT, timer.key, "stop"))
            .addAction(R.drawable.ic_timer, context.resources.getQuantityString(R.plurals.snooze_for, timer.snoozeMinutes, timer.snoozeMinutes), broadcast(context, ACT, timer.key, "snooze"))
            .addAction(R.drawable.ic_timer, context.getString(R.string.dismiss), broadcast(context, ACT, timer.key, "stop"))
            .build()
        if (tone != "none") {
            note.flags = note.flags or Notification.FLAG_INSISTENT
        }
        NotificationManagerCompat.from(context).notify(timer.key, NOTE, note)
    }

    /** Android ties a sound to a channel, so each tone has its own. */
    private fun channel(context: Context, tone: String): String {
        val id = "timer_$tone"
        val importance = if (tone == "none") NotificationManager.IMPORTANCE_LOW else NotificationManager.IMPORTANCE_HIGH
        val channel = NotificationChannel(id, context.getString(names.getValue(tone)), importance)
        val raw = tones[tone]
        if (raw != null) {
            channel.setSound(
                Uri.parse("android.resource://${context.packageName}/$raw"),
                AudioAttributes.Builder().setUsage(AudioAttributes.USAGE_ALARM).setContentType(AudioAttributes.CONTENT_TYPE_SONIFICATION).build(),
            )
            channel.enableVibration(true)
            channel.vibrationPattern = longArrayOf(0, 400, 300, 400, 900)
        } else {
            channel.setSound(null, null)
        }
        context.getSystemService(NotificationManager::class.java).createNotificationChannel(channel)
        return id
    }

    private fun broadcast(context: Context, what: String, key: String, action: String = ""): PendingIntent {
        // The data makes each timer's intent its own. Extras alone would be shared.
        val intent = Intent(what, Uri.parse("lifedash://timer/$key/$action"), context, TimerReceiver::class.java)
            .putExtra(KEY, key).putExtra(ACTION, action)
        return PendingIntent.getBroadcast(context, 0, intent, PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT)
    }

    private const val NOTE = 1
}

class TimerReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        val key = intent.getStringExtra(Alarms.KEY)
        when (intent.action) {
            Alarms.RING -> {
                PhoneState(context).timers.firstOrNull { it.key == key && it.ringPhone }?.let { timer ->
                    if (timer.stateAt(System.currentTimeMillis()) == DashTimer.DONE) Alarms.ring(context, timer)
                }
                Alarms.sync(context)
                Widgets.update(context)
                // Tells the dashboard to settle it, and catches a dismissal made elsewhere.
                Dash.sendSoon(context)
            }
            Alarms.SETTLE -> if (key != null) Alarms.settle(context, key)
            Alarms.ACT -> if (key != null) Dash.act(context, key, intent.getStringExtra(Alarms.ACTION).orEmpty())
        }
    }
}

/** Android drops alarms at a restart, an update, and a clock change. */
class BootReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        if (intent.action !in setOf(Intent.ACTION_BOOT_COMPLETED, Intent.ACTION_MY_PACKAGE_REPLACED, Intent.ACTION_TIME_CHANGED)) return
        // A phone that was off, or whose clock moved, did not hold a check back.
        PhoneState(context).checkDue = 0
        Alarms.sync(context)
        Widgets.update(context)
        Dash.watch(context)
        Live.start(context)
        Dash.sendSoon(context)
    }
}
