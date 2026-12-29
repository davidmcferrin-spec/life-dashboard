package com.lifedash.healthbridge

import android.app.PendingIntent
import android.appwidget.AppWidgetManager
import android.appwidget.AppWidgetProvider
import android.content.Context
import android.content.Intent
import android.net.Uri
import android.os.Build
import android.view.View
import android.widget.RemoteViews
import android.widget.RemoteViewsService

/** Todos and the shopping list on the Home screen. */
class ListWidget : AppWidgetProvider() {
    override fun onUpdate(context: Context, manager: AppWidgetManager, ids: IntArray) {
        manager.updateAppWidget(ids, draw(context))
        manager.notifyAppWidgetViewDataChanged(ids, R.id.lines)
        Dash.watch(context)
    }

    override fun onReceive(context: Context, intent: Intent) {
        super.onReceive(context, intent)
        when (intent.action) {
            SHOW -> {
                PhoneState(context).listShown = intent.getStringExtra(WHICH).orEmpty()
                Widgets.update(context)
            }
            CHECK -> {
                val which = intent.getStringExtra(WHICH).orEmpty()
                val id = intent.getLongExtra(Widgets.AMOUNT, 0)
                PhoneState(context).lines(which).firstOrNull { it.id == id && id > 0 }?.let { Dash.check(context, which, it) }
            }
            UNDO -> Dash.uncheck(context)
        }
    }

    companion object {
        const val SHOW = "com.lifedash.healthbridge.LIST_SHOW"
        const val CHECK = "com.lifedash.healthbridge.LIST_CHECK"
        const val UNDO = "com.lifedash.healthbridge.LIST_UNDO"
        const val WHICH = "which"

        fun draw(context: Context): RemoteViews {
            val state = PhoneState(context)
            val which = state.listShown
            return RemoteViews(context.packageName, R.layout.widget_list).apply {
                for ((id, name) in listOf(R.id.list_todos to Lists.TODO, R.id.list_shopping to Lists.SHOPPING)) {
                    setTextViewText(id, title(context, state, name))
                    setInt(id, "setBackgroundResource", if (name == which) R.drawable.widget_button else 0)
                    setOnClickPendingIntent(id, tap(context, SHOW, name))
                }
                setTextViewText(R.id.list_empty, context.getString(empty(state, which)))
                setRemoteAdapter(R.id.lines, Intent(context, ListService::class.java))
                setEmptyView(R.id.lines, R.id.list_empty)
                // Android fills in which line was tapped, so this one intent has to be open to that.
                val open = if (Build.VERSION.SDK_INT >= 31) PendingIntent.FLAG_MUTABLE else 0
                setPendingIntentTemplate(
                    R.id.lines,
                    PendingIntent.getBroadcast(context, 1, Intent(CHECK, null, context, ListWidget::class.java), open or PendingIntent.FLAG_UPDATE_CURRENT),
                )
                setViewVisibility(R.id.list_undo, if (state.lastCheck != null) View.VISIBLE else View.GONE)
                setOnClickPendingIntent(R.id.list_undo, tap(context, UNDO, ""))
                val add = Intent(MainActivity.ADD, Uri.parse("lifedash://add/$which"), context, MainActivity::class.java).putExtra(WHICH, which)
                setOnClickPendingIntent(
                    R.id.list_add, PendingIntent.getActivity(context, 0, add, PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT),
                )
            }
        }

        fun title(context: Context, state: PhoneState, which: String): String {
            val name = context.getString(if (which == Lists.TODO) R.string.todos else R.string.shopping)
            val count = state.lines(which).size
            return if (count == 0) name else "$name $count"
        }

        fun empty(state: PhoneState, which: String): Int = when {
            state.lists == null -> R.string.list_unread
            which == Lists.TODO -> R.string.no_todos
            else -> R.string.no_shopping
        }

        private fun tap(context: Context, what: String, which: String): PendingIntent = PendingIntent.getBroadcast(
            context, 0, Intent(what, Uri.parse("lifedash://list/$what/$which"), context, ListWidget::class.java).putExtra(WHICH, which),
            PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT,
        )
    }
}

class ListService : RemoteViewsService() {
    override fun onGetViewFactory(intent: Intent): RemoteViewsFactory = ListRows(applicationContext)
}

class ListRows(private val context: Context) : RemoteViewsService.RemoteViewsFactory {
    private var which = Lists.TODO
    private var lines = emptyList<Line>()

    override fun onCreate() = Unit

    override fun onDataSetChanged() {
        val state = PhoneState(context)
        which = state.listShown
        lines = state.lines(which)
    }

    override fun onDestroy() = Unit

    override fun getCount(): Int = lines.size

    override fun getViewAt(position: Int): RemoteViews {
        // The list can get shorter while Android draws it.
        val line = lines.getOrNull(position) ?: Line(0, "", "")
        return RemoteViews(context.packageName, R.layout.widget_line).apply {
            setTextViewText(R.id.line_title, line.title)
            setTextViewText(R.id.line_extra, line.extra)
            setViewVisibility(R.id.line_extra, if (line.extra.isEmpty()) View.GONE else View.VISIBLE)
            setContentDescription(R.id.line_check, context.getString(R.string.check_named, line.title))
            // One the dashboard has not saved has no number to check off yet.
            setViewVisibility(R.id.line_check, if (line.id > 0) View.VISIBLE else View.INVISIBLE)
            setOnClickFillInIntent(R.id.line_check, Intent().putExtra(ListWidget.WHICH, which).putExtra(Widgets.AMOUNT, line.id))
        }
    }

    override fun getLoadingView(): RemoteViews? = null

    override fun getViewTypeCount(): Int = 1

    override fun getItemId(position: Int): Long = position.toLong()

    override fun hasStableIds(): Boolean = false
}
