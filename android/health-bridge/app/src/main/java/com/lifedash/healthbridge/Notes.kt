package com.lifedash.healthbridge

import android.annotation.SuppressLint
import android.app.Activity
import android.app.ActivityManager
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
import android.os.PowerManager
import androidx.core.app.NotificationCompat
import androidx.core.app.NotificationManagerCompat
import androidx.core.content.ContextCompat
import java.text.DateFormat

/** Dashboard notifications on this phone: alerts, reminders, and messages. Timers have Alarms. */
object Notes {
    const val DISMISS = "com.lifedash.healthbridge.NOTE_DISMISS"
    const val YES = "com.lifedash.healthbridge.ASK_YES"
    const val NO = "com.lifedash.healthbridge.ASK_NO"
    const val CHECK = "com.lifedash.healthbridge.NOTE_CHECK"
    const val ID = "id"
    const val TAG = "note"
    private const val URGENT = "dash_urgent"
    private const val NORMAL = "dash_normal"
    private const val QUIET = "dash_quiet"
    private const val SILENT = "dash_silent"
    private const val SILENT_ID = 3
    private const val REFUSED_ID = 4
    private const val NOT_RUN_ID = 9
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
        val state = PhoneState(context)
        val now = System.currentTimeMillis()
        if (Awake.late(state.checkDue, now)) state.checkHeld = now
        state.checkDue = now + EVERY_MS
        val pending = PendingIntent.getBroadcast(
            context, 0, Intent(CHECK, null, context, NoteReceiver::class.java), PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT,
        )
        context.getSystemService(AlarmManager::class.java)
            .setAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, now + EVERY_MS, pending)
    }

    fun awake(context: Context): Awake {
        val state = PhoneState(context)
        val exempt = context.getSystemService(PowerManager::class.java).isIgnoringBatteryOptimizations(context.packageName)
        // What was held back before the person allowed it says nothing about now.
        if (!exempt) state.checkHeld = 0
        return Awake.of(context.getSystemService(ActivityManager::class.java).isBackgroundRestricted, exempt, state.checkHeld, System.currentTimeMillis())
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
        val answer = { action: String, name: Int ->
            val tap = PendingIntent.getBroadcast(
                context, 0, Intent(action, data, context, NoteReceiver::class.java).putExtra(ID, note.id), PendingIntent.FLAG_IMMUTABLE,
            )
            // A yes may open a door, so a locked phone has to be unlocked for it.
            NotificationCompat.Action.Builder(R.drawable.ic_bell, context.getString(name), tap).setAuthenticationRequired(action == YES).build()
        }
        val actions = if (note.ask > 0) listOf(answer(YES, R.string.yes), answer(NO, R.string.no))
        else listOf(NotificationCompat.Action.Builder(R.drawable.ic_bell, context.getString(R.string.dismiss), dismiss).build())
        val built = NotificationCompat.Builder(context, channel(context, if (note.pushed) QUIET else if (note.urgent) URGENT else NORMAL))
            .setSmallIcon(R.drawable.ic_bell)
            .setColor(ContextCompat.getColor(context, R.color.accent))
            .setContentTitle(note.title)
            .setContentText(note.body)
            .setStyle(NotificationCompat.BigTextStyle().bigText(note.body))
            .setPriority(if (note.pushed) NotificationCompat.PRIORITY_LOW else if (note.urgent) NotificationCompat.PRIORITY_HIGH else NotificationCompat.PRIORITY_DEFAULT)
            // The lock screen says that something came, and not what.
            .setVisibility(NotificationCompat.VISIBILITY_PRIVATE)
            .setAutoCancel(true)
            .setContentIntent(open)
            .setDeleteIntent(dismiss)
            .apply { actions.forEach(::addAction) }
            .build()
        NotificationManagerCompat.from(context).notify(TAG, note.id.toInt(), built)
    }

    /** The dashboard cannot say this itself. It is told once, and leaves when the dashboard answers. */
    fun silent(context: Context, since: Long) = own(
        context, SILENT_ID, SILENT, context.getString(R.string.silent_title),
        context.getString(R.string.silent_body, DateFormat.getTimeInstance(DateFormat.SHORT).format(since)),
    )

    fun answered(context: Context) = NotificationManagerCompat.from(context).cancel(SILENT_ID)

    /** Something typed or shared here that the dashboard will never take. Losing it without a word would be worse. */
    fun refused(context: Context, what: String, why: String) = own(
        context, REFUSED_ID, NORMAL, context.getString(R.string.refused_title), listOf(what, why).filter { it.isNotBlank() }.joinToString("\n"),
    )

    /** An automation started from a widget, where there is no room to say why. */
    fun notRun(context: Context, name: String, why: String) = own(context, NOT_RUN_ID, NORMAL, context.getString(R.string.not_run_title, name), why)

    @SuppressLint("MissingPermission")
    private fun own(context: Context, id: Int, channel: String, title: String, body: String) {
        if (!Alarms.allowed(context)) return
        val open = PendingIntent.getActivity(context, 0, Intent(context, MainActivity::class.java), PendingIntent.FLAG_IMMUTABLE)
        NotificationManagerCompat.from(context).notify(
            id,
            NotificationCompat.Builder(context, channel(context, channel))
                .setSmallIcon(R.drawable.ic_bell)
                .setColor(ContextCompat.getColor(context, R.color.accent))
                .setContentTitle(title)
                .setContentText(body)
                .setStyle(NotificationCompat.BigTextStyle().bigText(body))
                .setAutoCancel(true)
                .setContentIntent(open)
                .build(),
        )
    }

    /** Each has its own switch and sound in Android's settings for this app. */
    private fun channel(context: Context, id: String): String {
        val (name, importance) = when (id) {
            URGENT -> R.string.notes_urgent to NotificationManager.IMPORTANCE_HIGH
            QUIET -> R.string.notes_quiet to NotificationManager.IMPORTANCE_LOW
            SILENT -> R.string.notes_silent to NotificationManager.IMPORTANCE_DEFAULT
            else -> R.string.notes_normal to NotificationManager.IMPORTANCE_DEFAULT
        }
        val channel = NotificationChannel(id, context.getString(name), importance)
        channel.enableVibration(id == URGENT)
        context.getSystemService(NotificationManager::class.java).createNotificationChannel(channel)
        return id
    }
}

class NoteReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        when (intent.action) {
            Notes.CHECK -> {
                PhoneState(context).checkRan = System.currentTimeMillis()
                Notes.arm(context)
                Live.start(context)
                Dash.sendSoon(context)
                Where.tick(context)
            }
            Notes.YES, Notes.NO -> Dash.answer(context, intent.getLongExtra(Notes.ID, 0), intent.action == Notes.YES)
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
