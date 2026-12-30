package com.lifedash.healthbridge

import android.appwidget.AppWidgetManager
import android.content.ComponentName
import android.content.Intent
import android.os.Bundle
import android.view.View
import android.widget.Button
import android.widget.LinearLayout
import android.widget.TextView
import androidx.appcompat.app.AppCompatActivity
import androidx.lifecycle.lifecycleScope
import kotlinx.coroutines.launch

/** What a new automation widget does. It offers the ones picked for the phone, and the page with all of them. */
class PickActivity : AppCompatActivity() {
    private val state by lazy { PhoneState(this) }
    private var widget = AppWidgetManager.INVALID_APPWIDGET_ID

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        widget = intent.getIntExtra(AppWidgetManager.EXTRA_APPWIDGET_ID, AppWidgetManager.INVALID_APPWIDGET_ID)
        // Leaving without a pick puts no widget there.
        setResult(RESULT_CANCELED, Intent().putExtra(AppWidgetManager.EXTRA_APPWIDGET_ID, widget))
        if (AppWidgetManager.getInstance(this).getAppWidgetInfo(widget)?.provider != ComponentName(this, AutoWidget::class.java)) {
            finish()
            return
        }
        setContentView(R.layout.activity_pick)
        Insets.pad(findViewById(R.id.scroll))
        findViewById<View>(R.id.back).setOnClickListener { finish() }
        paint()
        lifecycleScope.launch {
            Dash.refresh(this@PickActivity)
            paint()
        }
    }

    private fun paint() {
        val all = state.automations
        findViewById<TextView>(R.id.auto_empty).apply {
            text = getString(if (all == null) R.string.auto_unread else R.string.auto_empty)
            visibility = if (all.isNullOrEmpty()) View.VISIBLE else View.GONE
        }
        val list = findViewById<LinearLayout>(R.id.picks)
        list.removeAllViews()
        for (auto in all.orEmpty()) choice(list, auto.name, auto)
        choice(list, getString(R.string.auto_all), Auto(PhoneState.ALL, "", emptyList(), false))
    }

    private fun choice(list: LinearLayout, words: String, auto: Auto) {
        val button = layoutInflater.inflate(R.layout.item_pick, list, false) as Button
        button.text = words
        button.setOnClickListener {
            state.pick(widget, auto)
            AppWidgetManager.getInstance(this).updateAppWidget(widget, AutoWidget.draw(this, widget))
            Dash.watch(this)
            setResult(RESULT_OK, Intent().putExtra(AppWidgetManager.EXTRA_APPWIDGET_ID, widget))
            finish()
        }
        list.addView(button)
    }
}
