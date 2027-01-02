package com.lifedash.healthbridge

import android.Manifest
import android.app.TimePickerDialog
import android.content.ActivityNotFoundException
import android.content.Intent
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.provider.Settings
import android.text.format.DateFormat
import android.view.LayoutInflater
import android.view.View
import android.view.ViewGroup
import android.widget.ArrayAdapter
import android.widget.Button
import android.widget.CheckBox
import android.widget.EditText
import android.widget.LinearLayout
import android.widget.ProgressBar
import android.widget.Spinner
import android.widget.TextView
import androidx.activity.result.contract.ActivityResultContracts
import androidx.appcompat.app.AlertDialog
import androidx.appcompat.app.AppCompatActivity
import androidx.core.view.ViewCompat
import androidx.health.connect.client.HealthConnectClient
import androidx.health.connect.client.PermissionController
import androidx.health.connect.client.permission.HealthPermission
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.lifecycleScope
import androidx.lifecycle.repeatOnLifecycle
import com.google.android.material.button.MaterialButton
import com.google.android.material.dialog.MaterialAlertDialogBuilder
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import java.io.IOException
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
import java.time.format.DateTimeFormatter
import java.time.format.FormatStyle

/** Water, drinks, todos and shopping, the bowel log, timers, and the health sync. Everything that is set once lives in SettingsActivity. */
class MainActivity : AppCompatActivity() {
    private val store by lazy { SettingsStore(this) }
    private val state by lazy { PhoneState(this) }
    private val rows = mutableMapOf<String, View>()
    private var drawnNotes: List<Note>? = null
    private var drawnLines: Triple<String, List<Line>, Boolean>? = null
    private var allLines = false
    private var syncing = false
    private var logOpen = false
    private var readsClosed = true
    private var pastDenied = ""
    private var updating = false
    private val askNotifications = registerForActivityResult(ActivityResultContracts.RequestPermission()) { paintProblem() }

    private val askPast = registerForActivityResult(PermissionController.createRequestPermissionResultContract()) {
        lifecycleScope.launch {
            // It works without the one for a closed app, as long as the app is open.
            readsClosed = BridgeSync.readsClosed(this@MainActivity)
            if (HealthPermission.PERMISSION_READ_HEALTH_DATA_HISTORY in BridgeSync.missingForPast(this@MainActivity)) {
                pastDenied = getString(R.string.past_denied)
                paint()
            } else {
                startPast()
            }
        }
    }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        setContentView(R.layout.activity_main)
        Insets.pad(findViewById(R.id.scroll))
        click(R.id.open_settings) { startActivity(Intent(this, SettingsActivity::class.java)) }
        click(R.id.setup_button) { startActivity(Intent(this, SettingsActivity::class.java)) }
        click(R.id.open_dashboard) { openDashboard() }
        click(R.id.open_automations) { startActivity(Intent(this, AutomationsActivity::class.java)) }
        click(R.id.sync) { sync() }
        showLog(false)
        click(R.id.sync_log_toggle) { showLog(!logOpen) }
        click(R.id.past) { loadPast() }
        click(R.id.update_button) { update() }
        click(R.id.list_todos) { showList(Lists.TODO) }
        click(R.id.list_shopping) { showList(Lists.SHOPPING) }
        click(R.id.list_add) { askLine() }
        click(R.id.list_undo) {
            Dash.uncheck(this)
            paintLists()
        }
        click(R.id.list_more) {
            allLines = !allLines
            paintLists()
        }
        if (savedInstanceState == null) added(intent)
        click(R.id.water_custom) { askWater() }
        click(R.id.drink_ag1) { drink(Drinks.AG1) }
        click(R.id.drink_coffee) { drink(Drinks.COFFEE) }
        click(R.id.drink_undo) { undo() }
        click(R.id.bowel_undo) { undo() }
        click(R.id.pee_undo) { undo() }
        click(R.id.meal_undo) { undo() }
        click(R.id.pee_add) {
            Dash.addPee(this)
            paintBowel()
        }
        click(R.id.meal_add) { askMeal() }
        Widgets.BOWEL_CELLS.forEachIndexed { index, id -> click(id) { askBowel(index + 1) } }
        click(R.id.new_timer) { askTimer() }
        click(R.id.quick_focus) { startTimer(getString(R.string.focus_name), 25 * 60) }
        click(R.id.quick_break) { startTimer(getString(R.string.break_name), 5 * 60) }
        click(R.id.quick_ten) { startTimer(getString(R.string.minute_timer, 10), 10 * 60) }
        click(R.id.quick_stopwatch) { startTimer(getString(R.string.stopwatch), null) }
        lifecycleScope.launch {
            repeatOnLifecycle(Lifecycle.State.STARTED) {
                launch {
                    var turn = 0
                    while (true) {
                        Dash.refresh(this@MainActivity, notes = turn++ % NOTES_EVERY == 0)
                        paint()
                        delay(READ_MS)
                    }
                }
                while (true) {
                    paint()
                    delay(1000 - System.currentTimeMillis() % 1000)
                }
            }
        }
    }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        added(intent)
    }

    /** The plus on the widget. */
    private fun added(intent: Intent) {
        if (intent.action != ADD || !ready()) return
        state.listShown = intent.getStringExtra(ListWidget.WHICH).orEmpty()
        askLine()
    }

    override fun onStart() {
        super.onStart()
        if (ready()) Dash.watch(this)
        Live.start(this)
        PastWorker.resume(this)
        paint()
        lifecycleScope.launch { readsClosed = BridgeSync.readsClosed(this@MainActivity) }
        lifecycleScope.launch {
            Updates.check(this@MainActivity)
            paintUpdate()
        }
    }

    private fun ready() = store.baseUrl.isNotBlank() && store.token.isNotBlank()

    private fun paint() {
        val ready = ready()
        paintUpdate()
        show(R.id.setup_card, !ready)
        show(R.id.water_card, ready)
        show(R.id.open_automations, ready && state.automations != null)
        show(R.id.list_card, ready && state.lists != null)
        show(R.id.bowel_card, ready)
        show(R.id.meal_card, ready)
        show(R.id.timer_card, ready)
        show(R.id.health_card, ready)
        show(R.id.open_dashboard, ready)
        if (!ready) {
            show(R.id.notes_card, false)
            return
        }
        paintNotes()
        paintWater()
        paintLists()
        paintBowel()
        paintTimers()
        paintProblem()
        if (!syncing) {
            text(R.id.status, store.statusText())
            val log = store.logText()
            text(R.id.sync_log, log)
            show(R.id.sync_log_toggle, log.isNotEmpty())
            show(R.id.sync_log, logOpen && log.isNotEmpty())
        }
        paintPast()
    }

    private fun showLog(open: Boolean) {
        logOpen = open
        val button = findViewById<MaterialButton>(R.id.sync_log_toggle)
        button.setIconResource(if (open) R.drawable.ic_up else R.drawable.ic_down)
        ViewCompat.setStateDescription(button, getString(if (open) R.string.expanded else R.string.collapsed))
        show(R.id.sync_log, open)
    }

    private fun paintPast() {
        val past = state.past
        val running = past.state == Past.RUNNING
        val month = past.next.minusDays(1).format(MONTH)
        val said = when (past.state) {
            Past.RUNNING -> when {
                past.why.isNotEmpty() -> getString(R.string.past_waiting, past.why)
                past.part() == null -> getString(R.string.past_looking)
                else -> getString(R.string.past_running, month, past.from?.format(MONTH), past.percent()) + " " + getString(if (readsClosed) R.string.past_closed else R.string.past_open)
            }
            Past.PAUSED -> getString(R.string.past_paused, past.why)
            Past.STOPPED -> getString(R.string.past_stopped)
            Past.DONE -> past.reached?.let { getString(R.string.past_done, it.format(DAY)) } ?: getString(R.string.past_none)
            else -> pastDenied
        }
        val missed = if (past.missed.isEmpty()) "" else getString(R.string.past_missed, past.missed.joinToString { SyncLog.name(it) })
        val refused = if (past.refused == 0) "" else resources.getQuantityString(R.plurals.past_refused, past.refused, past.refused)
        val all = listOf(said, if (past.state == Past.IDLE) "" else pastDenied, missed, refused).filter { it.isNotEmpty() }.joinToString("\n")
        text(R.id.past_status, all)
        show(R.id.past_status, all.isNotEmpty())
        show(R.id.past_bar, running)
        findViewById<ProgressBar>(R.id.past_bar).progress = past.percent()
        text(R.id.past, getString(when (past.state) { Past.RUNNING -> R.string.stop; Past.PAUSED, Past.STOPPED -> R.string.past_go_on; else -> R.string.past_load }))
    }

    /** Health Connect gives an app 30 days unless the person allows more, so that is asked for first. */
    private fun loadPast() {
        if (state.past.state == Past.RUNNING) {
            PastWorker.stop(this)
            paint()
            return
        }
        lifecycleScope.launch {
            val missing = BridgeSync.missingForPast(this@MainActivity)
            when {
                missing.isEmpty() -> startPast()
                // Health Connect stops asking after two refusals. Its own page is then the only way.
                pastDenied.isNotEmpty() && HealthPermission.PERMISSION_READ_HEALTH_DATA_HISTORY in missing ->
                    open(HealthConnectClient.getHealthConnectManageDataIntent(this@MainActivity), R.id.past_status, R.string.past_denied)
                else -> askPast.launch(missing)
            }
        }
    }

    private fun startPast() {
        pastDenied = ""
        PastWorker.start(this)
        paint()
    }

    private fun paintUpdate() {
        val release = Updates.waiting(this)
        show(R.id.update_card, release != null)
        if (release != null) text(R.id.update_title, getString(R.string.update_ready, release.name))
    }

    private fun update() {
        val release = Updates.waiting(this) ?: return
        if (updating) return
        if (!Updates.canInstall(this)) {
            text(R.id.update_note, getString(R.string.update_allow))
            open(Intent(Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES, Uri.parse("package:$packageName")), R.id.update_note, R.string.update_allow)
            return
        }
        updating = true
        val button = findViewById<Button>(R.id.update_button)
        button.isEnabled = false
        text(R.id.update_note, getString(R.string.update_downloading, 0))
        lifecycleScope.launch {
            try {
                val apk = Updates.download(this@MainActivity, release) { done ->
                    runOnUiThread { if (updating) text(R.id.update_note, getString(R.string.update_downloading, done)) }
                }
                updating = false
                text(R.id.update_note, getString(R.string.update_help))
                open(Updates.installer(this@MainActivity, apk), R.id.update_note, R.string.update_no_installer)
            } catch (error: UpdateRefused) {
                text(R.id.update_note, error.message.orEmpty())
            } catch (_: IOException) {
                text(R.id.update_note, getString(R.string.update_failed))
            } finally {
                updating = false
                button.isEnabled = true
            }
        }
    }

    private fun open(intent: Intent, line: Int, problem: Int) {
        try {
            startActivity(intent)
        } catch (_: ActivityNotFoundException) {
            text(line, getString(problem))
        }
    }

    private fun paintNotes() {
        val notes = state.notes
        show(R.id.notes_card, notes.isNotEmpty())
        if (notes == drawnNotes) return
        drawnNotes = notes
        val list = findViewById<LinearLayout>(R.id.notes)
        list.removeAllViews()
        for (note in notes.take(NOTES_SHOWN)) {
            val row = layoutInflater.inflate(R.layout.item_note, list, false)
            row.findViewById<TextView>(R.id.note_title).text = note.title
            row.findViewById<TextView>(R.id.note_body).apply {
                text = note.body
                visibility = if (note.body.isBlank()) View.GONE else View.VISIBLE
            }
            row.findViewById<View>(R.id.note_open).setOnClickListener { NoteActivity.open(this, note.id) }
            val asks = note.ask > 0
            row.findViewById<Button>(R.id.note_yes).apply {
                visibility = if (asks) View.VISIBLE else View.GONE
                contentDescription = getString(R.string.yes_named, note.title)
                setOnClickListener {
                    Dash.answer(this@MainActivity, note.id, true)
                    paintNotes()
                }
            }
            row.findViewById<Button>(R.id.note_dismiss).apply {
                if (asks) setText(R.string.no)
                contentDescription = getString(if (asks) R.string.no_named else R.string.dismiss_named, note.title)
                setOnClickListener {
                    if (asks) Dash.answer(this@MainActivity, note.id, false) else Dash.readNote(this@MainActivity, note.id)
                    paintNotes()
                }
            }
            list.addView(row)
        }
    }

    private fun paintProblem() {
        val problem = state.problem.ifBlank {
            when {
                !Alarms.allowed(this) -> getString(R.string.notifications_off)
                Notes.awake(this) != Awake.FREE -> getString(R.string.awake_problem)
                state.listsRefused.isNotBlank() -> state.listsRefused
                state.notesRefused -> getString(R.string.notes_refused)
                state.whereEvery > 0 && !Where.allowedAlways(this) -> getString(R.string.where_denied)
                else -> ""
            }
        }
        show(R.id.problem, problem.isNotBlank())
        text(R.id.problem, problem)
    }

    private fun paintWater() {
        val unit = state.waterUnit
        val total = state.waterToday()
        text(R.id.water_total, Water.progress(total, state.waterGoal, unit))
        findViewById<ProgressBar>(R.id.water_bar).progress = Water.percent(total, state.waterGoal)
        val quick = Water.quick(unit)
        listOf(R.id.water_small to quick[0], R.id.water_large to quick[1]).forEach { (id, ml) ->
            text(id, "+" + Water.amount(ml, unit))
            click(id) { addWater(ml) }
        }
        val waiting = state.outbox.waterFor(state.today())
        show(R.id.water_note, waiting != 0)
        text(R.id.water_note, getString(R.string.water_waiting, Water.amount(waiting, unit)))
        val drinks = state.drinks()
        text(R.id.drink_ag1, Widgets.ag1(this, drinks))
        findViewById<View>(R.id.drink_ag1).isEnabled = drinks.ag1At == null
        text(R.id.drink_coffee, Widgets.coffee(this, drinks))
        show(R.id.drink_undo, state.lastTap?.getString("kind") == Outbox.DRINK)
    }

    private fun showList(which: String) {
        state.listShown = which
        allLines = false
        paintLists()
        Widgets.update(this)
    }

    private fun paintLists() {
        val which = state.listShown
        for ((id, name) in listOf(R.id.list_todos to Lists.TODO, R.id.list_shopping to Lists.SHOPPING)) {
            text(id, ListWidget.title(this, state, name))
            findViewById<View>(id).run {
                if (isSelected == (name == which) && tag != null) return@run
                tag = name
                isSelected = name == which
                setBackgroundResource(if (isSelected) R.drawable.widget_button else 0)
            }
        }
        show(R.id.list_undo, state.lastCheck != null)
        val lines = state.lines(which)
        val drawn = Triple(which, lines, allLines)
        if (drawn == drawnLines) return
        drawnLines = drawn
        show(R.id.list_empty, lines.isEmpty())
        text(R.id.list_empty, getString(ListWidget.empty(state, which)))
        show(R.id.list_more, lines.size > LINES_SHOWN)
        text(R.id.list_more, if (allLines) getString(R.string.show_fewer) else getString(R.string.show_all, lines.size))
        val list = findViewById<LinearLayout>(R.id.lines)
        list.removeAllViews()
        for (line in if (allLines) lines else lines.take(LINES_SHOWN)) {
            val row = layoutInflater.inflate(R.layout.item_line, list, false)
            row.findViewById<TextView>(R.id.line_extra).apply {
                text = line.extra
                visibility = if (line.extra.isEmpty()) View.GONE else View.VISIBLE
            }
            row.findViewById<CheckBox>(R.id.line_check).apply {
                text = line.title
                // One the dashboard has not saved has no number to check off yet.
                isEnabled = line.id > 0
                setOnClickListener {
                    Dash.check(this@MainActivity, which, line)
                    paintLists()
                }
            }
            list.addView(row)
        }
    }

    private fun askLine() {
        val which = state.listShown
        val view = layoutInflater.inflate(R.layout.dialog_line, null)
        val words = view.findViewById<EditText>(R.id.line_text)
        form(getString(if (which == Lists.TODO) R.string.new_todo else R.string.new_shopping), R.string.add, view) {
            val text = words.text.toString().trim()
            if (text.isEmpty()) {
                words.error = getString(R.string.line_empty)
                return@form false
            }
            Dash.addLine(this, which, text)
            paintLists()
            true
        }
    }

    private fun paintBowel() {
        text(R.id.bowel_last, state.bowelLast()?.let { Bowel.said(it, System.currentTimeMillis()) } ?: getString(R.string.bowel_none))
        show(R.id.bowel_undo, state.lastTap?.getString("kind") == Outbox.BOWEL)
        text(R.id.pee_last, state.pee().said(System.currentTimeMillis()))
        show(R.id.pee_undo, state.lastWas(Pee.KIND))
        val meal = state.lastTap?.takeIf { state.lastWas(Tap.MEAL) }
        text(R.id.meal_last, meal?.let { getString(R.string.meal_logged, it.getString("title"), Drinks.clock(it.getLong("logged"), ZoneId.systemDefault())) } ?: getString(R.string.meal_none))
        show(R.id.meal_undo, meal != null)
    }

    /** A few words, or a tap on something eaten before. The numbers are added on the dashboard. */
    private fun askMeal() {
        val view = layoutInflater.inflate(R.layout.dialog_meal, null)
        val words = view.findViewById<EditText>(R.id.meal_text)
        val again = view.findViewById<LinearLayout>(R.id.meal_again)
        var open: AlertDialog? = null
        fun log(meal: Line) {
            Dash.addMeal(this, meal)
            paintBowel()
        }
        val recent = state.lines(Lists.MEALS)
        view.findViewById<View>(R.id.meal_again_title).visibility = if (recent.isEmpty()) View.GONE else View.VISIBLE
        for (meal in recent) {
            val row = layoutInflater.inflate(R.layout.item_meal, again, false) as Button
            row.text = meal.title
            row.setOnClickListener {
                log(meal)
                open?.dismiss()
            }
            again.addView(row)
        }
        open = form(getString(R.string.meal_title), R.string.save, view) {
            val text = words.text.toString().trim()
            if (text.isEmpty()) {
                words.error = getString(R.string.meal_empty)
                return@form false
            }
            log(Line(0, text, ""))
            true
        }
    }

    private fun drink(kind: String) {
        Dash.addDrink(this, kind)
        paintWater()
    }

    private fun undo() {
        Dash.undo(this)
        paintWater()
        paintBowel()
    }

    /** The type is already picked, so Save is the second and last tap. */
    private fun askBowel(type: Int) {
        val view = layoutInflater.inflate(R.layout.dialog_bowel, null)
        val time = view.findViewById<Button>(R.id.bowel_time)
        var at: Long? = null
        time.setOnClickListener {
            val zone = ZoneId.systemDefault()
            val shown = Instant.ofEpochMilli(at ?: System.currentTimeMillis()).atZone(zone)
            TimePickerDialog(this, { _, hour, minute ->
                val picked = Bowel.pick(hour, minute, System.currentTimeMillis(), zone)
                at = picked
                val yesterday = Instant.ofEpochMilli(picked).atZone(zone).toLocalDate() != LocalDate.now(zone)
                time.text = getString(if (yesterday) R.string.bowel_yesterday else R.string.bowel_today, Drinks.clock(picked, zone))
            }, shown.hour, shown.minute, DateFormat.is24HourFormat(this)).show()
        }
        val boxes = listOf(R.id.tag_strained, R.id.tag_urgent, R.id.tag_incomplete, R.id.tag_smelly, R.id.tag_blood)
        val title = getString(R.string.bowel_title, type, resources.getStringArray(R.array.bristol)[type - 1])
        form(title, R.string.save, view) {
            val tags = Bowel.TAGS.filterIndexed { index, _ -> view.findViewById<CheckBox>(boxes[index]).isChecked }
            Dash.addBowel(this, type, at ?: System.currentTimeMillis(), tags, view.findViewById<EditText>(R.id.bowel_notes).text.toString().trim())
            paintBowel()
            true
        }
    }

    private fun addWater(ml: Int) {
        Dash.addWater(this, ml)
        paintWater()
    }

    private fun paintTimers() {
        val now = System.currentTimeMillis()
        val list = findViewById<LinearLayout>(R.id.timers)
        val timers = DashTimer.order(state.timers, now)
        show(R.id.no_timers, timers.isEmpty())
        val keys = timers.map { it.key }
        rows.keys.filterNot { it in keys }.forEach { list.removeView(rows.remove(it)) }
        timers.forEachIndexed { index, timer ->
            val row = rows.getOrPut(timer.key) {
                LayoutInflater.from(this).inflate(R.layout.item_timer, list, false)
            }
            if (list.indexOfChild(row) != index) {
                (row.parent as? ViewGroup)?.removeView(row)
                list.addView(row, index)
            }
            paintTimer(row, timer, now)
        }
    }

    private fun paintTimer(row: View, timer: DashTimer, now: Long) {
        val current = timer.stateAt(now)
        row.findViewById<TextView>(R.id.name).text =
            if (current == DashTimer.DONE) getString(R.string.timer_finished, timer.name) else timer.name
        row.findViewById<TextView>(R.id.clock).apply {
            text = if (timer.mode == "until" && current == DashTimer.IDLE) "" else DashTimer.clock(timer.secondsAt(now))
            setTextColor(getColor(if (current == DashTimer.DONE) R.color.warn else R.color.text))
        }
        val main = row.findViewById<Button>(R.id.main_action)
        val (label, action) = when (current) {
            DashTimer.RUNNING -> R.string.pause to "pause"
            DashTimer.PAUSED -> R.string.resume to "start"
            DashTimer.DONE -> R.string.snooze to "snooze"
            else -> R.string.start to "start"
        }
        main.setText(label)
        // A timer that runs until a time of day cannot pause, and the dashboard works out its next finish.
        main.visibility = if (timer.mode == "until" && current != DashTimer.DONE) View.GONE else View.VISIBLE
        main.setOnClickListener { act(timer.key, action) }
        row.findViewById<Button>(R.id.stop).apply {
            setText(if (current == DashTimer.DONE) R.string.dismiss else R.string.stop)
            visibility = if (current == DashTimer.IDLE) View.GONE else View.VISIBLE
            setOnClickListener { act(timer.key, "stop") }
        }
    }

    private fun act(key: String, action: String) {
        Dash.act(this, key, action)
        paintTimers()
    }

    private fun startTimer(name: String, seconds: Long?, sound: String = "chime", snooze: Int = 5, keep: Boolean = false, pod: Boolean = true) {
        if (Build.VERSION.SDK_INT >= 33 && !Alarms.allowed(this)) askNotifications.launch(Manifest.permission.POST_NOTIFICATIONS)
        Dash.newTimer(this, name, seconds, sound, snooze, keep, pod)
        paintTimers()
    }

    private fun askWater() {
        val view = layoutInflater.inflate(R.layout.dialog_water, null)
        val amount = view.findViewById<EditText>(R.id.amount)
        val unit = state.waterUnit
        amount.hint = Water.label(unit)
        form(getString(R.string.log_water), R.string.add, view) {
            val ml = amount.text.toString().toDoubleOrNull()?.let { Water.toMl(it, unit) } ?: 0
            if (ml !in -3000..3000 || ml == 0) {
                amount.error = getString(R.string.water_range)
                return@form false
            }
            addWater(ml)
            true
        }
    }

    private fun askTimer() {
        val view = layoutInflater.inflate(R.layout.dialog_timer, null)
        val sounds = listOf("chime", "bell", "builtin", "none")
        val sound = view.findViewById<Spinner>(R.id.sound)
        sound.adapter = ArrayAdapter(
            this, android.R.layout.simple_spinner_dropdown_item,
            listOf(R.string.tone_chime, R.string.tone_bell, R.string.tone_beep, R.string.tone_none).map { getString(it) },
        )
        form(getString(R.string.new_timer), R.string.start, view) {
            fun number(id: Int) = view.findViewById<EditText>(id).text.toString().toLongOrNull() ?: 0
            val seconds = number(R.id.hours) * 3600 + number(R.id.minutes) * 60 + number(R.id.seconds)
            if (seconds !in 1..86_400) {
                view.findViewById<EditText>(R.id.minutes).error = getString(R.string.timer_range)
                return@form false
            }
            val snooze = number(R.id.snooze_minutes)
            if (snooze !in 1..60) {
                view.findViewById<EditText>(R.id.snooze_minutes).error = getString(R.string.snooze_range)
                return@form false
            }
            val name = view.findViewById<EditText>(R.id.name).text.toString().trim().ifBlank { getString(R.string.timer) }
            startTimer(
                name, seconds, sounds[sound.selectedItemPosition], snooze.toInt(),
                keep = view.findViewById<CheckBox>(R.id.keep).isChecked, pod = view.findViewById<CheckBox>(R.id.ring_pod).isChecked,
            )
            true
        }
    }

    /** A dialog that stays open until what was typed is usable. */
    private fun form(title: String, button: Int, view: View, save: () -> Boolean): AlertDialog {
        val dialog = MaterialAlertDialogBuilder(this).setTitle(title).setView(view)
            .setNegativeButton(R.string.cancel, null).setPositiveButton(button, null).create()
        dialog.setOnShowListener {
            dialog.getButton(AlertDialog.BUTTON_POSITIVE).setOnClickListener { if (save()) dialog.dismiss() }
        }
        dialog.show()
        return dialog
    }

    private fun sync() {
        val button = findViewById<Button>(R.id.sync)
        button.isEnabled = false
        syncing = true
        text(R.id.status, getString(R.string.syncing))
        lifecycleScope.launch {
            try {
                BridgeSync(this@MainActivity).run()
            } catch (error: kotlinx.coroutines.CancellationException) {
                throw error
            } catch (error: Exception) {
                store.remember(error.message?.ifBlank { null } ?: error.javaClass.simpleName, "")
            } finally {
                syncing = false
                button.isEnabled = true
            }
            Dash.refresh(this@MainActivity)
            paint()
        }
    }

    private fun openDashboard() {
        open(Intent(Intent.ACTION_VIEW, Uri.parse(store.baseUrl)), R.id.status, R.string.no_browser)
    }

    private fun click(id: Int, run: () -> Unit) = findViewById<View>(id).setOnClickListener { run() }

    private fun text(id: Int, value: String) {
        val view = findViewById<TextView>(id)
        if (view.text.toString() != value) view.text = value
    }

    private fun show(id: Int, visible: Boolean) {
        findViewById<View>(id).visibility = if (visible) View.VISIBLE else View.GONE
    }

    companion object {
        private val MONTH = DateTimeFormatter.ofPattern("MMMM yyyy")
        private val DAY = DateTimeFormatter.ofLocalizedDate(FormatStyle.LONG)
        const val ADD = "com.lifedash.healthbridge.LIST_ADD"
        private const val LINES_SHOWN = 6
        private const val READ_MS = 5_000L
        private const val NOTES_EVERY = 6
        private const val NOTES_SHOWN = 5
    }
}
