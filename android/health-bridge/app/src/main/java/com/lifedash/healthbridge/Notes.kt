package com.lifedash.healthbridge

import android.annotation.SuppressLint
import android.app.Activity
import android.app.AlarmManager
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.ActivityNotFoundException
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.net.Uri
import android.os.Bundle
import androidx.core.app.NotificationCompat
import androidx.core.app.NotificationManagerCompat
import androidx.core.content.ContextCompat

/** Dashboard notifications on this phone: alerts, reminders, and messages. Timers have Alarms. */
object Notes {
    const val DISMISS = "com.lifedash.healthbridge.NOTE_DISMISS"
    const val CHECK = "com.lifedash.healthbridge.NOTE_CHECK"
    const val ID = "id"
    const val TAG = "note"
    private const val URGENT = "dash_urgent"
    private const val NORMAL = "dash_normal"
    private const val EVERY_MS = 10 * 60_000L

    /** Show what is new, and take away what was read on another device. */
    fun sync(context: Context) {
        val state = PhoneState(context)
        val notes = state.notes
        val fresh = state.claimNotes()
        if (Alarms.allowed(context)) notes.filter { it.id in fresh }.forEach { show(context, it) }
        val unread = notes.map { it.id.toInt() }.toSet()
        context.getSystemService(NotificationManager::class.java).activeNotifications
            .filter { it.tag == TAG && it.id !in unread }
            .forEach { quiet(context, it.id.toLong()) }
    }

    fun quiet(context: Context, id: Long) = NotificationManagerCompat.from(context).cancel(TAG, id.toInt())

    /**
     * Look again in about 10 minutes, also while the phone sleeps. Android runs repeating
     * background work every 15 minutes at best, and much later on a sleeping phone.
     */
    fun arm(context: Context) {
        val store = SettingsStore(context)
        if (store.baseUrl.isBlank() || store.token.isBlank()) return
        val pending = PendingIntent.getBroadcast(
            context, 0, Intent(CHECK, null, context, NoteReceiver::class.java), PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT,
        )
        context.getSystemService(AlarmManager::class.java)
            .setAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, System.currentTimeMillis() + EVERY_MS, pending)
    }

    @SuppressLint("MissingPermission")
    private fun show(context: Context, note: Note) {
        // The data makes each one's intent its own.
        val data = Uri.parse("lifedash://note/${note.id}")
        val open = PendingIntent.getActivity(
            context, 0, Intent(Intent.ACTION_VIEW, data, context, NoteActivity::class.java).putExtra(ID, note.id), PendingIntent.FLAG_IMMUTABLE,
        )
        val dismiss = PendingIntent.getBroadcast(
            context, 0, Intent(DISMISS, data, context, NoteReceiver::class.java).putExtra(ID, note.id), PendingIntent.FLAG_IMMUTABLE,
        )
        val built = NotificationCompat.Builder(context, channel(context, note.urgent))
            .setSmallIcon(R.drawable.ic_bell)
            .setColor(ContextCompat.getColor(context, R.color.accent))
            .setContentTitle(note.title)
            .setContentText(note.body)
            .setStyle(NotificationCompat.BigTextStyle().bigText(note.body))
            .setPriority(if (note.urgent) NotificationCompat.PRIORITY_HIGH else NotificationCompat.PRIORITY_DEFAULT)
            // The lock screen says that something came, and not what.
            .setVisibility(NotificationCompat.VISIBILITY_PRIVATE)
            .setAutoCancel(true)
            .setContentIntent(open)
            .setDeleteIntent(dismiss)
            .addAction(R.drawable.ic_bell, context.getString(R.string.dismiss), dismiss)
            .build()
        NotificationManagerCompat.from(context).notify(TAG, note.id.toInt(), built)
    }

    private fun channel(context: Context, urgent: Boolean): String {
        val id = if (urgent) URGENT else NORMAL
        val channel = NotificationChannel(
            id, context.getString(if (urgent) R.string.notes_urgent else R.string.notes_normal),
            if (urgent) NotificationManager.IMPORTANCE_HIGH else NotificationManager.IMPORTANCE_DEFAULT,
        )
        channel.enableVibration(urgent)
        context.getSystemService(NotificationManager::class.java).createNotificationChannel(channel)
        return id
    }
}

class NoteReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        when (intent.action) {
            Notes.CHECK -> {
                Notes.arm(context)
                Dash.sendSoon(context)
            }
            Notes.DISMISS -> Dash.readNote(context, intent.getLongExtra(Notes.ID, 0))
        }
    }
}

/** A tap on a notification marks it read and opens its page. It never shows a screen of its own. */
class NoteActivity : Activity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        open(this, intent.getLongExtra(Notes.ID, 0))
        finish()
    }

    companion object {
        fun open(context: Activity, id: Long) {
            val note = PhoneState(context).notes.firstOrNull { it.id == id }
            val base = SettingsStore(context).baseUrl
            Dash.readNote(context, id)
            try {
                context.startActivity(Intent(Intent.ACTION_VIEW, Uri.parse(note?.address(base) ?: base)))
            } catch (_: ActivityNotFoundException) {
                context.startActivity(Intent(context, MainActivity::class.java))
            }
        }
    }
}
