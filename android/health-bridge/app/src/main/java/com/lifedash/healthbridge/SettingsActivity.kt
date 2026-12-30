package com.lifedash.healthbridge

import android.Manifest
import android.annotation.SuppressLint
import android.content.ActivityNotFoundException
import android.content.Intent
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.provider.Settings
import android.view.View
import android.widget.AdapterView
import android.widget.ArrayAdapter
import android.widget.EditText
import android.widget.Spinner
import android.widget.TextView
import androidx.activity.result.contract.ActivityResultContracts
import androidx.appcompat.app.AppCompatActivity
import androidx.health.connect.client.PermissionController
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.lifecycleScope
import androidx.lifecycle.repeatOnLifecycle
import com.google.android.material.dialog.MaterialAlertDialogBuilder
import com.google.android.material.materialswitch.MaterialSwitch
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import java.text.DateFormat

/** The address, the token, and what the phone may do. */
class SettingsActivity : AppCompatActivity() {
    private val store by lazy { SettingsStore(this) }
    private val healthRequest = registerForActivityResult(PermissionController.createRequestPermissionResultContract()) { granted ->
        val wanted = BridgeSync.permissions(this)
        note(getString(R.string.health_granted, wanted.count { granted.contains(it) }, wanted.size))
    }
    private val noticeRequest = registerForActivityResult(ActivityResultContracts.RequestPermission()) { granted ->
        // After two refusals Android stops asking, and only its own page can turn it on.
        if (!granted) openNoticeSettings()
    }

    private val whereRequest = registerForActivityResult(ActivityResultContracts.RequestMultiplePermissions()) { answers ->
        // Android stops asking after two refusals. Its page for this app is then the only way.
        if (answers.values.any { it }) askWhere() else openAppSettings()
        paintWhere()
    }
    private val alwaysRequest = registerForActivityResult(ActivityResultContracts.RequestPermission()) { granted ->
        if (granted) Where.tick(this, now = true)
        paintWhere()
    }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        setContentView(R.layout.activity_settings)
        Insets.pad(findViewById(R.id.scroll))
        if (savedInstanceState == null) {
            field(R.id.base_url).setText(store.baseUrl)
            field(R.id.token).setText(store.token)
            field(R.id.access_client_id).setText(store.accessClientId)
            field(R.id.access_client_secret).setText(store.accessClientSecret)
            field(R.id.interval).setText(store.intervalMinutes.toString())
        }
        findViewById<View>(R.id.back).setOnClickListener { finish() }
        findViewById<View>(R.id.permissions).setOnClickListener { healthRequest.launch(BridgeSync.permissions(this)) }
        findViewById<View>(R.id.notifications).setOnClickListener {
            if (Build.VERSION.SDK_INT >= 33 && !Alarms.allowed(this)) noticeRequest.launch(Manifest.permission.POST_NOTIFICATIONS) else openNoticeSettings()
        }
        click(R.id.awake_allow) { allowAwake() }
        findViewById<MaterialSwitch>(R.id.live).apply {
            isChecked = PhoneState(this@SettingsActivity).live
            setOnCheckedChangeListener { _, on ->
                PhoneState(this@SettingsActivity).live = on
                if (on) Live.start(this@SettingsActivity) else Live.stop(this@SettingsActivity)
                paintLive()
            }
        }
        lifecycleScope.launch {
            repeatOnLifecycle(Lifecycle.State.RESUMED) {
                while (true) {
                    paintLive()
                    delay(1_000)
                }
            }
        }
        findViewById<View>(R.id.save).setOnClickListener { save() }
        val every = findViewById<Spinner>(R.id.where_every)
        every.adapter = ArrayAdapter(
            this, android.R.layout.simple_spinner_dropdown_item,
            Where.CHOICES.map { if (it == 0) getString(R.string.where_off) else getString(R.string.where_minutes, it) },
        )
        every.setSelection(Where.CHOICES.indexOf(PhoneState(this).whereEvery))
        every.onItemSelectedListener = object : AdapterView.OnItemSelectedListener {
            // Also called once when the page opens, with the saved choice.
            override fun onItemSelected(parent: AdapterView<*>, view: View?, position: Int, id: Long) = pickWhere(Where.CHOICES[position])

            override fun onNothingSelected(parent: AdapterView<*>) = Unit
        }
        click(R.id.where_allow) { askWhere() }
        updateNote(getString(R.string.update_version, BuildConfig.VERSION_NAME, BuildConfig.VERSION_CODE))
        findViewById<View>(R.id.update_check).setOnClickListener { checkUpdates() }
    }

    /** Allowing it all the time happens on Android's own page, so the answer is read when the person comes back. */
    override fun onResume() {
        super.onResume()
        paintWhere()
        paintAwake()
    }

    private fun paintLive() {
        findViewById<TextView>(R.id.live_note).setText(if (PhoneState(this).live) LiveService.said(Live.link) else R.string.live_help)
    }

    private fun paintAwake() {
        val awake = Notes.awake(this)
        val ran = PhoneState(this).checkRan
        val said = getString(
            when (awake) {
                Awake.FREE -> R.string.awake_free
                Awake.SAVING -> R.string.awake_saving
                Awake.STOPPED -> R.string.awake_stopped
                Awake.HELD -> R.string.awake_held
            },
        )
        val last = if (ran == 0L) getString(R.string.awake_never) else getString(R.string.awake_last, DateFormat.getDateTimeInstance(DateFormat.MEDIUM, DateFormat.SHORT).format(ran))
        val samsung = if (awake != Awake.HELD && Build.MANUFACTURER.equals("samsung", ignoreCase = true)) getString(R.string.awake_samsung) else ""
        findViewById<TextView>(R.id.awake_note).text = listOf(said, last, samsung).filter { it.isNotEmpty() }.joinToString("\n")
        findViewById<View>(R.id.awake_allow).visibility = if (awake == Awake.FREE) View.GONE else View.VISIBLE
    }

    /** Play forbids asking for this directly in most apps. This one is not on Play, and without it alerts do not arrive. */
    @SuppressLint("BatteryLife")
    private fun allowAwake() {
        if (Notes.awake(this) != Awake.SAVING) {
            openAppSettings()
            return
        }
        try {
            startActivity(Intent(Settings.ACTION_REQUEST_IGNORE_BATTERY_OPTIMIZATIONS, Uri.parse("package:$packageName")))
        } catch (_: ActivityNotFoundException) {
            openAppSettings()
        }
    }

    private fun pickWhere(minutes: Int) {
        val state = PhoneState(this)
        if (state.whereEvery == minutes) return
        state.whereEvery = minutes
        state.whereAt = 0
        if (minutes == 0) Dash.forgetPlaces(this) else if (!Where.allowedAlways(this)) askWhere() else Where.tick(this, now = true)
        paintWhere()
    }

    /** Android asks in two steps: first while the app is open, and then all the time. */
    private fun askWhere() {
        when {
            Where.allowedAlways(this) -> Where.tick(this, now = true)
            !Where.allowed(this) -> whereRequest.launch(Where.FOREGROUND)
            else -> MaterialAlertDialogBuilder(this).setTitle(R.string.where_always).setMessage(R.string.where_always_help)
                .setNegativeButton(R.string.cancel, null)
                .setPositiveButton(R.string.where_open) { _, _ -> alwaysRequest.launch(Manifest.permission.ACCESS_BACKGROUND_LOCATION) }
                .show()
        }
    }

    private fun paintWhere() {
        val state = PhoneState(this)
        val on = state.whereEvery > 0
        val allowed = Where.allowedAlways(this)
        findViewById<View>(R.id.where_allow).visibility = if (on && !allowed) View.VISIBLE else View.GONE
        findViewById<TextView>(R.id.where_note).text = when {
            !on -> getString(R.string.where_help)
            !allowed -> getString(R.string.where_denied)
            !state.whereFound -> getString(R.string.where_lost)
            state.whereAt == 0L -> getString(R.string.where_soon)
            else -> getString(R.string.where_last, DateFormat.getDateTimeInstance(DateFormat.MEDIUM, DateFormat.SHORT).format(state.whereAt))
        }
    }

    private fun save() {
        val base = SettingsStore.normalizedHttps(field(R.id.base_url).text.toString())
        if (base == null) {
            field(R.id.base_url).error = getString(R.string.https_only)
            field(R.id.base_url).requestFocus()
            return
        }
        store.baseUrl = base
        store.token = field(R.id.token).text.toString()
        store.accessClientId = field(R.id.access_client_id).text.toString()
        store.accessClientSecret = field(R.id.access_client_secret).text.toString()
        store.intervalMinutes = field(R.id.interval).text.toString().toIntOrNull() ?: 60
        field(R.id.base_url).setText(base)
        field(R.id.interval).setText(store.intervalMinutes.toString())
        SyncWorker.schedule(this, store.intervalMinutes.toLong())
        Dash.watch(this)
        // A new address or token needs a new connection.
        Live.stop(this)
        Live.start(this)
        note(getString(R.string.checking))
        lifecycleScope.launch {
            val problem = Dash.refresh(this@SettingsActivity)
            note(if (store.token.isBlank()) getString(R.string.saved_no_token) else problem.ifBlank { getString(R.string.saved_connected) })
        }
    }

    private fun checkUpdates() {
        updateNote(getString(R.string.update_checking))
        lifecycleScope.launch {
            val problem = Updates.check(this@SettingsActivity, now = true)
            val release = Updates.waiting(this@SettingsActivity)
            updateNote(
                when {
                    problem.isNotEmpty() -> problem
                    release != null -> getString(R.string.update_found, release.name)
                    else -> getString(R.string.update_current, BuildConfig.VERSION_NAME, BuildConfig.VERSION_CODE)
                },
            )
        }
    }

    private fun updateNote(text: String) {
        findViewById<TextView>(R.id.update_note).text = text
    }

    private fun openAppSettings() {
        startActivity(Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.parse("package:$packageName")))
    }

    private fun click(id: Int, run: () -> Unit) = findViewById<View>(id).setOnClickListener { run() }

    private fun openNoticeSettings() {
        startActivity(Intent(Settings.ACTION_APP_NOTIFICATION_SETTINGS).putExtra(Settings.EXTRA_APP_PACKAGE, packageName))
    }

    private fun field(id: Int): EditText = findViewById(id)

    private fun note(text: String) {
        findViewById<TextView>(R.id.note).text = text
    }
}
