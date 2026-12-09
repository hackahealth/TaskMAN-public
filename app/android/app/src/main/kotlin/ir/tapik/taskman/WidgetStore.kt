package ir.tapik.taskman

import android.content.Context
import org.json.JSONArray
import org.json.JSONObject

/**
 * Data shared between the Flutter app and the home-screen widgets, kept in the shared_preferences file
 * ("FlutterSharedPreferences", keys carry the "flutter." prefix):
 *  - flutter.widget.tasks: JSON written by the app (lib/mobile/home_widgets.dart): {title, empty, more, items:[{id,title,sub,overdue,p}]}
 *  - flutter.widget.done:  JSON list [{id, at}] of tasks ticked on the widget; the app marks them done on its next start/resume.
 */
object WidgetStore {
    const val EXTRA_OPEN_TASK = "open_task_id"
    const val EXTRA_QUICK_CAPTURE = "quick_capture_mode"
    const val ACTION_DONE = "ir.tapik.taskman.widget.DONE"
    const val EXTRA_TASK_ID = "task_id"

    private const val KEY_TASKS = "flutter.widget.tasks"
    private const val KEY_DONE = "flutter.widget.done"

    data class Item(val id: String, val title: String, val sub: String, val overdue: Boolean, val priority: Int)

    data class Data(val title: String?, val empty: String?, val more: Int, val items: List<Item>)

    private fun prefs(c: Context) = c.getSharedPreferences("FlutterSharedPreferences", Context.MODE_PRIVATE)

    fun read(c: Context): Data {
        val raw = prefs(c).getString(KEY_TASKS, null) ?: return Data(null, null, 0, emptyList())
        return try {
            val o = JSONObject(raw)
            val arr = o.optJSONArray("items") ?: JSONArray()
            val items = ArrayList<Item>()
            for (i in 0 until arr.length()) {
                val it = arr.optJSONObject(i) ?: continue
                val id = it.optString("id")
                if (id.isEmpty()) continue
                items.add(
                    Item(
                        id,
                        it.optString("title"),
                        it.optString("sub"),
                        it.optBoolean("overdue", false),
                        it.optInt("p", 1),
                    )
                )
            }
            Data(
                o.optString("title").ifEmpty { null },
                o.optString("empty").ifEmpty { null },
                o.optInt("more", 0),
                items,
            )
        } catch (_: Exception) {
            Data(null, null, 0, emptyList())
        }
    }

    /** Queues the task for the app and hides it from the widget at once. */
    fun markDone(c: Context, taskId: String) {
        val p = prefs(c)
        val done = try {
            JSONArray(p.getString(KEY_DONE, "[]"))
        } catch (_: Exception) {
            JSONArray()
        }
        done.put(JSONObject().put("id", taskId).put("at", System.currentTimeMillis()))
        val editor = p.edit().putString(KEY_DONE, done.toString())
        val raw = p.getString(KEY_TASKS, null)
        if (raw != null) {
            try {
                val o = JSONObject(raw)
                val arr = o.optJSONArray("items") ?: JSONArray()
                val kept = JSONArray()
                for (i in 0 until arr.length()) {
                    val it = arr.optJSONObject(i) ?: continue
                    if (it.optString("id") != taskId) kept.put(it)
                }
                o.put("items", kept)
                editor.putString(KEY_TASKS, o.toString())
            } catch (_: Exception) {
            }
        }
        editor.apply()
    }

    /** Redraws every TaskMAN widget on the home screen. */
    fun refreshAll(c: Context) {
        TaskListWidget.updateAll(c)
        QuickAddWidget.updateAll(c)
    }
}
