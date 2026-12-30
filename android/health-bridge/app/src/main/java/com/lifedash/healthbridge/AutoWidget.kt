package com.lifedash.healthbridge

import android.app.PendingIntent
import android.appwidget.AppWidgetManager
import android.appwidget.AppWidgetProvider
import android.content.Context
import android.content.Intent
import android.net.Uri
import android.view.View
import android.widget.RemoteViews

/** One automation on a button, or the way to the page with all of them. Each widget keeps what was picked for it. */
class AutoWidget : AppWidgetProvider() {
    override fun onUpdate(context: Context, manager: AppWidgetManager, ids: IntArray) {
        ids.forEach { manager.updateAppWidget(it, draw(context, it)) }
        Dash.watch(context)
    }

    override fun onDeleted(context: Context, ids: IntArray) = ids.forEach { PhoneState(context).pick(it, null) }

    override fun onReceive(context: Context, intent: Intent) {
        super.onReceive(context, intent)
        if (intent.action != RUN) return
        val state = PhoneState(context)
        val picked = state.picked(intent.getIntExtra(AppWidgetManager.EXTRA_APPWIDGET_ID, 0)) ?: return
        val auto = state.automations?.firstOrNull { it.id == picked.id } ?: return
        // One that asks opens the app for it. This is a tap on a widget that was drawn before that changed.
        if (!auto.asks) RunWorker.start(context, auto, sure = false, widget = true) else Widgets.update(context)
    }

    companion object {
        const val RUN = "com.lifedash.healthbridge.AUTO_RUN"

        fun draw(context: Context, widget: Int): RemoteViews {
            val state = PhoneState(context)
            val picked = state.picked(widget)
            val all = state.automations
            val auto = all?.firstOrNull { it.id == picked?.id }
            val listed = picked != null && picked.id == PhoneState.ALL
            val gone = picked == null || (!listed && all != null && auto == null)
            val now = System.currentTimeMillis()
            val run = picked?.let { state.run(it.id) }?.takeIf { !gone && it.shown(now) }
            val name = if (listed) context.getString(R.string.auto_list) else auto?.name ?: picked?.name.orEmpty()
            val said = when {
                gone -> context.getString(R.string.auto_pick)
                run != null -> word(context, run)
                else -> ""
            }
            return RemoteViews(context.packageName, R.layout.widget_auto).apply {
                setTextViewText(R.id.auto_name, name)
                setViewVisibility(R.id.auto_name, if (name.isEmpty()) View.GONE else View.VISIBLE)
                setTextViewText(R.id.auto_said, said)
                setTextColor(R.id.auto_said, context.getColor(if (run?.state == AutoRun.FAILED) R.color.warn else R.color.accent))
                setViewVisibility(R.id.auto_said, if (said.isEmpty()) View.GONE else View.VISIBLE)
                setViewVisibility(R.id.auto_icon, if (said.isEmpty()) View.VISIBLE else View.GONE)
                val told = if (listed || gone) name else context.getString(R.string.auto_run_named, name)
                setContentDescription(R.id.widget_root, listOf(told, said).filter { it.isNotEmpty() }.joinToString(". "))
                setOnClickPendingIntent(
                    R.id.widget_root,
                    when {
                        gone -> open(context, Intent(context, PickActivity::class.java), "pick/$widget", widget)
                        listed -> open(context, Intent(context, AutomationsActivity::class.java), "all", widget)
                        auto == null || auto.asks -> open(
                            context, Intent(context, AutomationsActivity::class.java).putExtra(AutomationsActivity.ASK, picked!!.id), "ask/${picked.id}", widget,
                        )
                        else -> PendingIntent.getBroadcast(
                            context, 0,
                            Intent(RUN, Uri.parse("lifedash://auto/run/$widget"), context, AutoWidget::class.java).putExtra(AppWidgetManager.EXTRA_APPWIDGET_ID, widget),
                            PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT,
                        )
                    },
                )
            }
        }

        fun word(context: Context, run: AutoRun): String = context.getString(
            when (run.state) {
                AutoRun.GOING -> R.string.auto_going
                AutoRun.DONE -> R.string.auto_done
                AutoRun.STARTED -> R.string.auto_started
                else -> R.string.auto_failed
            },
        )

        private fun open(context: Context, intent: Intent, path: String, widget: Int): PendingIntent = PendingIntent.getActivity(
            context, 0, intent.setData(Uri.parse("lifedash://auto/$path")).putExtra(AppWidgetManager.EXTRA_APPWIDGET_ID, widget),
            PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT,
        )
    }
}
