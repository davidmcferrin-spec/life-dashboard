package com.lifedash.healthbridge

import android.content.ActivityNotFoundException
import android.content.Intent
import android.net.Uri
import android.os.Bundle
import android.view.View
import android.widget.Button
import android.widget.LinearLayout
import android.widget.TextView
import androidx.appcompat.app.AppCompatActivity
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.lifecycleScope
import androidx.lifecycle.repeatOnLifecycle
import com.google.android.material.dialog.MaterialAlertDialogBuilder
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch

/** The automations picked for the phone, each with a Run button. */
class AutomationsActivity : AppCompatActivity() {
    private val state by lazy { PhoneState(this) }
    private var drawn: List<Pair<Auto, AutoRun?>>? = null

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        setContentView(R.layout.activity_automations)
        Insets.pad(findViewById(R.id.scroll))
        findViewById<View>(R.id.back).setOnClickListener { finish() }
        findViewById<View>(R.id.auto_choose).setOnClickListener { choose() }
        if (savedInstanceState == null) asked(intent)
        lifecycleScope.launch {
            repeatOnLifecycle(Lifecycle.State.STARTED) {
                launch {
                    while (true) {
                        Dash.refresh(this@AutomationsActivity)
                        paint()
                        delay(READ_MS)
                    }
                }
                while (true) {
                    paint()
                    delay(PAINT_MS)
                }
            }
        }
    }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        asked(intent)
    }

    /** A tap on the widget of one that asks first. */
    private fun asked(intent: Intent) {
        val id = intent.getLongExtra(ASK, 0)
        state.automations?.firstOrNull { it.id == id }?.let(::run)
    }

    private fun run(auto: Auto) {
        if (state.run(auto.id)?.going(System.currentTimeMillis()) == true) return
        if (!auto.asks) {
            start(auto, false)
            return
        }
        MaterialAlertDialogBuilder(this)
            .setTitle(getString(R.string.auto_ask, auto.name))
            .setMessage(auto.does.joinToString("\n") { "• $it" } + "\n\n" + getString(R.string.auto_ask_help))
            .setNegativeButton(R.string.cancel, null)
            .setPositiveButton(R.string.auto_run) { _, _ -> start(auto, true) }
            .show()
    }

    private fun start(auto: Auto, sure: Boolean) {
        RunWorker.start(this, auto, sure, widget = false)
        paint()
    }

    private fun paint() {
        val all = state.automations
        val now = System.currentTimeMillis()
        val problem = state.problem.ifBlank { state.listsRefused }
        text(R.id.problem, problem)
        text(R.id.auto_empty, if (all == null) getString(R.string.auto_unread) else if (all.isEmpty()) getString(R.string.auto_empty) else "")
        val rows = all.orEmpty().map { it to state.run(it.id)?.takeIf { run -> run.shown(now) } }
        if (rows == drawn) return
        drawn = rows
        val list = findViewById<LinearLayout>(R.id.autos)
        list.removeAllViews()
        for ((auto, run) in rows) {
            val row = layoutInflater.inflate(R.layout.item_auto, list, false)
            row.findViewById<TextView>(R.id.auto_title).text = auto.name
            row.findViewById<TextView>(R.id.auto_does).text = auto.does.joinToString(", then ")
            row.findViewById<TextView>(R.id.auto_result).apply {
                visibility = if (run == null) View.GONE else View.VISIBLE
                if (run != null) {
                    text = AutoWidget.word(context, run) + if (run.said.isEmpty()) "" else ": " + run.said
                    setTextColor(getColor(if (run.state == AutoRun.FAILED) R.color.warn else R.color.accent))
                }
            }
            row.findViewById<Button>(R.id.auto_button).apply {
                contentDescription = getString(R.string.auto_run_named, auto.name)
                isEnabled = run?.state != AutoRun.GOING
                setOnClickListener { run(auto) }
            }
            list.addView(row)
        }
    }

    private fun choose() {
        try {
            startActivity(Intent(Intent.ACTION_VIEW, Uri.parse(SettingsStore(this).baseUrl + "/automations")))
        } catch (_: ActivityNotFoundException) {
            text(R.id.auto_empty, getString(R.string.no_browser))
        }
    }

    private fun text(id: Int, value: String) {
        val view = findViewById<TextView>(id)
        if (view.text.toString() != value) view.text = value
        view.visibility = if (value.isEmpty()) View.GONE else View.VISIBLE
    }

    companion object {
        const val ASK = "ask"
        private const val READ_MS = 15_000L
        private const val PAINT_MS = 500L
    }
}
