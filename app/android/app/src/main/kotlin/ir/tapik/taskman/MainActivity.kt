package ir.tapik.taskman

import android.content.Intent
import io.flutter.embedding.android.FlutterActivity
import io.flutter.embedding.engine.FlutterEngine
import io.flutter.plugin.common.MethodChannel

class MainActivity : FlutterActivity() {
    private var channel: MethodChannel? = null
    private var widgetChannel: MethodChannel? = null
    private var launchedFromCallNote = false

    /** Set when a home-screen widget started the app (open a task / quick capture); read once by Flutter. */
    private var launchAction: Map<String, String>? = null

    override fun configureFlutterEngine(flutterEngine: FlutterEngine) {
        super.configureFlutterEngine(flutterEngine)
        launchedFromCallNote = intent?.getBooleanExtra(CallNotes.EXTRA_OPEN, false) == true
        launchAction = widgetAction(intent)
        channel = MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "ir.tapik.taskman/intent").also {
            it.setMethodCallHandler { call, result ->
                when (call.method) {
                    "launchedFromCallNote" -> {
                        result.success(launchedFromCallNote)
                        launchedFromCallNote = false
                    }
                    else -> result.notImplemented()
                }
            }
        }
        // Home-screen widgets (lib/mobile/home_widgets.dart, lib/mobile/mobile_hooks.dart).
        widgetChannel = MethodChannel(flutterEngine.dartExecutor.binaryMessenger, "ir.tapik.taskman/widgets").also {
            it.setMethodCallHandler { call, result ->
                when (call.method) {
                    "launchAction" -> {
                        result.success(launchAction)
                        launchAction = null
                    }
                    "update" -> {
                        WidgetStore.refreshAll(applicationContext)
                        result.success(null)
                    }
                    else -> result.notImplemented()
                }
            }
        }
    }

    private fun widgetAction(i: Intent?): Map<String, String>? {
        val task = i?.getStringExtra(WidgetStore.EXTRA_OPEN_TASK)
        val mode = i?.getStringExtra(WidgetStore.EXTRA_QUICK_CAPTURE)
        return when {
            !task.isNullOrBlank() -> mapOf("task" to task)
            !mode.isNullOrBlank() -> mapOf("capture" to mode)
            else -> null
        }
    }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        setIntent(intent)
        if (intent.getBooleanExtra(CallNotes.EXTRA_OPEN, false)) {
            channel?.invokeMethod("openCallNotes", null)
        }
        val action = widgetAction(intent) ?: return
        val ch = widgetChannel
        if (ch == null) {
            launchAction = action
            return
        }
        action["task"]?.let { ch.invokeMethod("openTask", it) }
        action["capture"]?.let { ch.invokeMethod("quickCapture", it) }
    }
}
