package com.lifedash.healthbridge

import android.app.PendingIntent
import android.appwidget.AppWidgetManager
import android.appwidget.AppWidgetProvider
import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.net.Uri
import android.os.SystemClock
import android.view.View
import android.widget.RemoteViews

/** Draws the Home screen widgets from what the phone already knows. */
object Widgets {
    const val ADD_WATER = "com.lifedash.healthbridge.ADD_WATER"
    const val QUICK_TIMER = "com.lifedash.healthbridge.QUICK_TIMER"
    const val TIMER_ACT = "com.lifedash.healthbridge.TIMER_ACT"
    const val ADD_DRINK = "com.lifedash.healthbridge.ADD_DRINK"
    const val ADD_BOWEL = "com.lifedash.healthbridge.ADD_BOWEL"
    const val ADD_PEE = "com.lifedash.healthbridge.ADD_PEE"
    const val UNDO = "com.lifedash.healthbridge.UNDO"
    const val AMOUNT = "amount"

    /** ADD_DRINK carries one of these, since a tap carries a number. */
    val DRINKS = listOf(Drinks.AG1, Drinks.COFFEE)

    /** A chronometer drops the part second. The app and the dashboard round a countdown up. */
    private const val ROUND_UP = 999L

    fun update(context: Context) {
        val manager = AppWidgetManager.getInstance(context)
        manager.getAppWidgetIds(ComponentName(context, WaterWidget::class.java)).takeIf { it.isNotEmpty() }
            ?.let { manager.updateAppWidget(it, water(context)) }
        manager.getAppWidgetIds(ComponentName(context, TimerWidget::class.java)).takeIf { it.isNotEmpty() }
            ?.let { manager.updateAppWidget(it, timer(context)) }
        manager.getAppWidgetIds(ComponentName(context, BowelWidget::class.java)).takeIf { it.isNotEmpty() }
            ?.let { manager.updateAppWidget(it, bowel(context)) }
        manager.getAppWidgetIds(ComponentName(context, PeeWidget::class.java)).takeIf { it.isNotEmpty() }
            ?.let { manager.updateAppWidget(it, pee(context)) }
        manager.getAppWidgetIds(ComponentName(context, ListWidget::class.java)).takeIf { it.isNotEmpty() }?.let {
            manager.updateAppWidget(it, ListWidget.draw(context))
            manager.notifyAppWidgetViewDataChanged(it, R.id.lines)
        }
        manager.getAppWidgetIds(ComponentName(context, AutoWidget::class.java)).forEach { manager.updateAppWidget(it, AutoWidget.draw(context, it)) }
    }

    fun water(context: Context): RemoteViews {
        val state = PhoneState(context)
        val total = state.waterToday()
        val unit = state.waterUnit
        val quick = Water.quick(unit)
        return RemoteViews(context.packageName, R.layout.widget_water).apply {
            setTextViewText(R.id.water_total, Water.amount(total, unit))
            setTextViewText(R.id.water_goal, if (state.waterGoal > 0) context.getString(R.string.of_goal, Water.amount(state.waterGoal, unit)) else "")
            setProgressBar(R.id.water_bar, 100, Water.percent(total, state.waterGoal), false)
            setTextViewText(R.id.water_small, "+" + Water.amount(quick[0], unit))
            setTextViewText(R.id.water_large, "+" + Water.amount(quick[1], unit))
            setOnClickPendingIntent(R.id.water_small, tap(context, WaterWidget::class.java, ADD_WATER, quick[0].toLong()))
            setOnClickPendingIntent(R.id.water_large, tap(context, WaterWidget::class.java, ADD_WATER, quick[1].toLong()))
            val drinks = state.drinks()
            setTextViewText(R.id.drink_ag1, ag1(context, drinks))
            setTextViewText(R.id.drink_coffee, coffee(context, drinks))
            setOnClickPendingIntent(R.id.drink_ag1, tap(context, WaterWidget::class.java, ADD_DRINK, 0))
            setOnClickPendingIntent(R.id.drink_coffee, tap(context, WaterWidget::class.java, ADD_DRINK, 1))
            setOnClickPendingIntent(R.id.widget_root, open(context))
        }
    }

    fun ag1(context: Context, drinks: Drinks): String = drinks.ag1At?.let { context.getString(R.string.ag1_at, it) } ?: context.getString(R.string.ag1)

    fun coffee(context: Context, drinks: Drinks): String =
        if (drinks.coffees > 0) context.getString(R.string.coffee_count, drinks.coffees) else context.getString(R.string.coffee)

    val BOWEL_CELLS = listOf(R.id.bowel_1, R.id.bowel_2, R.id.bowel_3, R.id.bowel_4, R.id.bowel_5, R.id.bowel_6, R.id.bowel_7)

    fun bowel(context: Context): RemoteViews {
        val state = PhoneState(context)
        val last = state.bowelLast()
        return RemoteViews(context.packageName, R.layout.widget_bowel).apply {
            setTextViewText(R.id.bowel_last, last?.let { Bowel.said(it, System.currentTimeMillis()) } ?: context.getString(R.string.bowel_none))
            BOWEL_CELLS.forEachIndexed { index, id ->
                setOnClickPendingIntent(id, tap(context, BowelWidget::class.java, ADD_BOWEL, index + 1L))
            }
            setViewVisibility(R.id.bowel_undo, if (state.lastTap?.getString("kind") == Outbox.BOWEL) View.VISIBLE else View.GONE)
            setOnClickPendingIntent(R.id.bowel_undo, tap(context, BowelWidget::class.java, UNDO, 0))
            setOnClickPendingIntent(R.id.widget_root, open(context))
        }
    }

    fun pee(context: Context): RemoteViews {
        val state = PhoneState(context)
        return RemoteViews(context.packageName, R.layout.widget_pee).apply {
            setTextViewText(R.id.pee_last, state.pee().said(System.currentTimeMillis()))
            setOnClickPendingIntent(R.id.pee_add, tap(context, PeeWidget::class.java, ADD_PEE, 0))
            setViewVisibility(R.id.pee_undo, if (state.lastWas(Pee.KIND)) View.VISIBLE else View.GONE)
            setOnClickPendingIntent(R.id.pee_undo, tap(context, PeeWidget::class.java, UNDO, 1))
            setOnClickPendingIntent(R.id.widget_root, open(context))
        }
    }

    fun timer(context: Context): RemoteViews {
        val now = System.currentTimeMillis()
        val first = DashTimer.order(PhoneState(context).timers, now).firstOrNull { it.stateAt(now) != DashTimer.IDLE }
        return RemoteViews(context.packageName, R.layout.widget_timer).apply {
            setOnClickPendingIntent(R.id.widget_root, open(context))
            listOf(R.id.timer_quick_a to 5L, R.id.timer_quick_b to 10L, R.id.timer_quick_c to 25L).forEach { (id, minutes) ->
                setTextViewText(id, context.getString(R.string.minutes_short, minutes))
                setOnClickPendingIntent(id, tap(context, TimerWidget::class.java, QUICK_TIMER, minutes))
            }
            setViewVisibility(R.id.timer_quick, if (first == null) View.VISIBLE else View.GONE)
            setViewVisibility(R.id.timer_actions, if (first == null) View.GONE else View.VISIBLE)
            setViewVisibility(R.id.timer_clock, if (first == null) View.GONE else View.VISIBLE)
            if (first == null) {
                setTextViewText(R.id.timer_name, context.getString(R.string.start_a_timer))
                return@apply
            }
            val current = first.stateAt(now)
            val running = current == DashTimer.RUNNING
            setTextViewText(R.id.timer_name, if (current == DashTimer.DONE) context.getString(R.string.timer_finished, first.name) else first.name)
            val up = first.mode == "up"
            val base = SystemClock.elapsedRealtime() +
                (if (up) (first.startedAt ?: now) - now else (first.endsAt ?: now) - now + ROUND_UP)
            setChronometerCountDown(R.id.timer_clock, !up)
            // A stopped chronometer still draws its base, so a paused timer shows its text instead.
            setChronometer(R.id.timer_clock, if (running) base else SystemClock.elapsedRealtime(), null, running)
            if (!running) setTextViewText(R.id.timer_clock, DashTimer.clock(first.secondsAt(now)))
            val second = when (current) {
                DashTimer.DONE -> "snooze" to R.string.snooze
                DashTimer.PAUSED -> "start" to R.string.resume
                else -> "pause" to R.string.pause
            }
            setTextViewText(R.id.timer_second, context.getString(second.second))
            setViewVisibility(R.id.timer_second, if (running && first.mode == "until") View.GONE else View.VISIBLE)
            setOnClickPendingIntent(R.id.timer_second, act(context, first.key, second.first))
            setTextViewText(R.id.timer_stop, context.getString(if (current == DashTimer.DONE) R.string.dismiss else R.string.stop))
            setOnClickPendingIntent(R.id.timer_stop, act(context, first.key, "stop"))
        }
    }

    private fun open(context: Context): PendingIntent =
        PendingIntent.getActivity(context, 0, Intent(context, MainActivity::class.java), PendingIntent.FLAG_IMMUTABLE)

    private fun tap(context: Context, target: Class<*>, what: String, amount: Long): PendingIntent =
        PendingIntent.getBroadcast(
            context, 0, Intent(what, Uri.parse("lifedash://widget/$what/$amount"), context, target).putExtra(AMOUNT, amount),
            PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT,
        )

    private fun act(context: Context, key: String, action: String): PendingIntent =
        PendingIntent.getBroadcast(
            context, 0,
            Intent(TIMER_ACT, Uri.parse("lifedash://widget/$key/$action"), context, TimerWidget::class.java)
                .putExtra(Alarms.KEY, key).putExtra(Alarms.ACTION, action),
            PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT,
        )
}

class WaterWidget : AppWidgetProvider() {
    override fun onUpdate(context: Context, manager: AppWidgetManager, ids: IntArray) {
        manager.updateAppWidget(ids, Widgets.water(context))
        Dash.watch(context)
    }

    override fun onReceive(context: Context, intent: Intent) {
        super.onReceive(context, intent)
        val ml = intent.getLongExtra(Widgets.AMOUNT, 0).toInt()
        if (intent.action == Widgets.ADD_WATER && ml > 0) Dash.addWater(context, ml)
        if (intent.action == Widgets.ADD_DRINK) Widgets.DRINKS.getOrNull(ml)?.let { Dash.addDrink(context, it) }
    }
}

class BowelWidget : AppWidgetProvider() {
    override fun onUpdate(context: Context, manager: AppWidgetManager, ids: IntArray) {
        manager.updateAppWidget(ids, Widgets.bowel(context))
        Dash.watch(context)
    }

    override fun onReceive(context: Context, intent: Intent) {
        super.onReceive(context, intent)
        val type = intent.getLongExtra(Widgets.AMOUNT, 0).toInt()
        if (intent.action == Widgets.ADD_BOWEL && type in 1..7) Dash.addBowel(context, type)
        if (intent.action == Widgets.UNDO && PhoneState(context).lastTap?.getString("kind") == Outbox.BOWEL) Dash.undo(context)
    }
}

class PeeWidget : AppWidgetProvider() {
    override fun onUpdate(context: Context, manager: AppWidgetManager, ids: IntArray) {
        manager.updateAppWidget(ids, Widgets.pee(context))
        Dash.watch(context)
    }

    override fun onReceive(context: Context, intent: Intent) {
        super.onReceive(context, intent)
        if (intent.action == Widgets.ADD_PEE) Dash.addPee(context)
        if (intent.action == Widgets.UNDO && PhoneState(context).lastWas(Pee.KIND)) Dash.undo(context)
    }
}

class TimerWidget : AppWidgetProvider() {
    override fun onUpdate(context: Context, manager: AppWidgetManager, ids: IntArray) {
        manager.updateAppWidget(ids, Widgets.timer(context))
        Dash.watch(context)
    }

    override fun onReceive(context: Context, intent: Intent) {
        super.onReceive(context, intent)
        when (intent.action) {
            Widgets.QUICK_TIMER -> {
                val minutes = intent.getLongExtra(Widgets.AMOUNT, 0)
                if (minutes > 0) Dash.newTimer(context, context.getString(R.string.minute_timer, minutes), minutes * 60, "chime", 5, false)
            }
            Widgets.TIMER_ACT -> Dash.act(context, intent.getStringExtra(Alarms.KEY).orEmpty(), intent.getStringExtra(Alarms.ACTION).orEmpty())
        }
    }
}
