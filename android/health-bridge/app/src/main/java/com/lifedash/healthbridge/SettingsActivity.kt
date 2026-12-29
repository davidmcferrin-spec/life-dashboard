package com.lifedash.healthbridge

import android.Manifest
import android.content.Intent
import android.os.Build
import android.os.Bundle
import android.provider.Settings
import android.view.View
import android.widget.EditText
import android.widget.TextView
import androidx.activity.result.contract.ActivityResultContracts
import androidx.appcompat.app.AppCompatActivity
import androidx.health.connect.client.PermissionController
import androidx.lifecycle.lifecycleScope
import com.google.android.material.materialswitch.MaterialSwitch
import kotlinx.coroutines.launch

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

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        setContentView(R.layout.activity_settings)
        Insets.pad(findViewById(R.id.scroll))
        val state = PhoneState(this)
        val ounces = findViewById<MaterialSwitch>(R.id.ounces)
        if (savedInstanceState == null) {
            field(R.id.base_url).setText(store.baseUrl)
            field(R.id.token).setText(store.token)
            field(R.id.access_client_id).setText(store.accessClientId)
            field(R.id.access_client_secret).setText(store.accessClientSecret)
            field(R.id.interval).setText(store.intervalMinutes.toString())
        }
        ounces.isChecked = state.ounces
        ounces.setOnCheckedChangeListener { _, checked ->
            state.ounces = checked
            Widgets.update(this)
        }
        findViewById<View>(R.id.back).setOnClickListener { finish() }
        findViewById<View>(R.id.permissions).setOnClickListener { healthRequest.launch(BridgeSync.permissions(this)) }
        findViewById<View>(R.id.notifications).setOnClickListener {
            if (Build.VERSION.SDK_INT >= 33 && !Alarms.allowed(this)) noticeRequest.launch(Manifest.permission.POST_NOTIFICATIONS) else openNoticeSettings()
        }
        findViewById<View>(R.id.save).setOnClickListener { save() }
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
        note(getString(R.string.checking))
        lifecycleScope.launch {
            val problem = Dash.refresh(this@SettingsActivity)
            note(if (store.token.isBlank()) getString(R.string.saved_no_token) else problem.ifBlank { getString(R.string.saved_connected) })
        }
    }

    private fun openNoticeSettings() {
        startActivity(Intent(Settings.ACTION_APP_NOTIFICATION_SETTINGS).putExtra(Settings.EXTRA_APP_PACKAGE, packageName))
    }

    private fun field(id: Int): EditText = findViewById(id)

    private fun note(text: String) {
        findViewById<TextView>(R.id.note).text = text
    }
}
