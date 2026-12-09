import 'dart:convert';
import 'dart:math' as math;

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../api.dart';
import '../l10n.dart';
import '../store.dart';
import 'common.dart';

class KnowledgeGraphPage extends StatefulWidget {
  const KnowledgeGraphPage({super.key, required this.projectId});
  final String projectId;
  @override
  State<KnowledgeGraphPage> createState() => _KnowledgeGraphPageState();
}

class _KnowledgeGraphPageState extends State<KnowledgeGraphPage> {
  final mission = TextEditingController();
  String mode = 'graph';
  int offset = 0;
  bool showCanvas = true;
  Future<Map<String, dynamic>>? data;
  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    mission.dispose();
    super.dispose();
  }

  void _load() {
    final api = context.read<Api>();
    setState(() {
      data = api.tool(
        switch (mode) {
          'audit' => 'audit_project_memory',
          'context' => 'get_mission_context',
          _ => 'get_knowledge_graph',
        },
        {
          'project_id': widget.projectId,
          if (mode != 'context') ...{'limit': 50, 'offset': offset},
          if (mode == 'context') ...{
            'mission': mission.text.trim(),
            'char_budget': 12000,
          },
        },
      );
    });
  }

  Future<void> _review(Map row, String state) async {
    try {
      await context.read<Api>().tool('set_graph_relation_state', {
        'project_id': widget.projectId,
        'edge_id': row['id'],
        'base_version': row['version_no'],
        'state': state,
      });
      if (mounted) _load();
    } catch (e) {
      if (mounted) toast(context, '$e');
    }
  }

  Future<void> _impact(Map<String, dynamic> source) async {
    final result = context.read<Api>().tool('get_change_impact', {
      'project_id': widget.projectId,
      'source': source,
      'depth': 3,
    });
    await showDialog<void>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text('تحلیل اثر تغییر'.tr),
        content: SizedBox(
          width: 600,
          child: FutureBuilder<Map<String, dynamic>>(
            future: result,
            builder: (_, snapshot) {
              if (snapshot.hasError) return Text('${snapshot.error}');
              if (!snapshot.hasData) {
                return const SizedBox(
                  height: 80,
                  child: Center(child: CircularProgressIndicator()),
                );
              }
              final r = snapshot.data!;
              final edges = r['affected_edges'] as List? ?? [];
              return SingleChildScrollView(
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    SelectableText(_reference(source)),
                    if (r['scan_has_more'] == true)
                      Text('نتیجه محدود است؛ همه روابط بررسی نشده‌اند.'.tr),
                    if (edges.isEmpty) Text('وابستگی ثبت‌شده‌ای پیدا نشد.'.tr),
                    for (final edge in edges)
                      Padding(
                        padding: const EdgeInsets.only(top: 12),
                        child: SelectableText(
                          edge is Map
                              ? '${edge['relation_type']}\n${_reference(edge['source_ref'])}\n${_reference(edge['target_ref'])}'
                              : '$edge',
                        ),
                      ),
                  ],
                ),
              );
            },
          ),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(ctx),
            child: Text('بستن'.tr),
          ),
        ],
      ),
    );
  }

  String _reference(Object? value) {
    if (value is! Map) return '$value';
    return value.entries.map((e) => '${e.key}: ${e.value}').join(' · ');
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(
      title: Text('گراف دانش و اعتبار حافظه'.tr),
      actions: [
        IconButton(
          onPressed: _load,
          icon: const Icon(Icons.refresh),
          tooltip: 'تازه‌سازی'.tr,
        ),
      ],
    ),
    body: Column(
      children: [
        Padding(
          padding: const EdgeInsets.all(12),
          child: Wrap(
            spacing: 8,
            children: [
              for (final entry in {
                'graph': 'روابط مستند'.tr,
                'audit': 'اعتبار حافظه'.tr,
                'context': 'زمینه متناسب با مأموریت'.tr,
              }.entries)
                ChoiceChip(
                  label: Text(entry.value),
                  selected: mode == entry.key,
                  onSelected: (_) {
                    mode = entry.key;
                    offset = 0;
                    if (mode != 'context' || mission.text.trim().isNotEmpty) {
                      _load();
                    } else {
                      setState(() {
                        data = null;
                      });
                    }
                  },
                ),
            ],
          ),
        ),
        if (mode == 'context')
          Padding(
            padding: const EdgeInsets.symmetric(horizontal: 16),
            child: TextField(
              controller: mission,
              minLines: 1,
              maxLines: 4,
              decoration: InputDecoration(
                labelText: 'مأموریت یا پرسش'.tr,
                suffixIcon: IconButton(
                  icon: const Icon(Icons.search),
                  onPressed: () {
                    if (mission.text.trim().isNotEmpty) _load();
                  },
                ),
              ),
              onSubmitted: (_) {
                if (mission.text.trim().isNotEmpty) _load();
              },
            ),
          ),
        Expanded(
          child: data == null
              ? Center(
                  child: Text(
                    'مأموریت را بنویسید تا منابع مرتبط بازیابی شوند.'.tr,
                  ),
                )
              : FutureBuilder<Map<String, dynamic>>(
                  future: data,
                  builder: (context, snapshot) {
                    if (snapshot.hasError) {
                      return Center(
                        child: Padding(
                          padding: const EdgeInsets.all(24),
                          child: Text('${snapshot.error}'),
                        ),
                      );
                    }
                    if (!snapshot.hasData) {
                      return const Center(child: CircularProgressIndicator());
                    }
                    final r = snapshot.data!;
                    final entries =
                        (r[mode == 'graph'
                                        ? 'edges'
                                        : mode == 'audit'
                                        ? 'memories'
                                        : 'facts']
                                    as List? ??
                                [])
                            .whereType<Map>()
                            .toList();
                    return ListView(
                      padding: const EdgeInsets.all(16),
                      children: [
                        if (mode == 'graph' && entries.isNotEmpty) ...[
                          SwitchListTile(
                            title: Text('نمای تعاملی گراف'.tr),
                            subtitle: Text(
                              'برای تحلیل اثر تغییر، یک گره را انتخاب کنید.'.tr,
                            ),
                            value: showCanvas,
                            onChanged: (v) => setState(() => showCanvas = v),
                          ),
                          if (showCanvas)
                            SizedBox(
                              height: 480,
                              child: KnowledgeGraphCanvas(
                                edges: entries,
                                onNodeTap: _impact,
                              ),
                            ),
                        ],
                        if (mode == 'context') ...[
                          Text(
                            r['complete'] == true
                                ? 'بازیابی در محدوده درخواستی کامل است.'.tr
                                : 'زمینه محدود است؛ موارد حذف‌شده را بررسی کنید.'
                                      .tr,
                          ),
                          for (final warning
                              in r['hypotheses_and_warnings'] as List? ?? [])
                            Card(
                              child: Padding(
                                padding: const EdgeInsets.all(12),
                                child: SelectableText(
                                  warning is Map
                                      ? '${warning['content'] ?? warning}'
                                      : '$warning',
                                ),
                              ),
                            ),
                          for (final omitted in r['omitted'] as List? ?? [])
                            Text('${'حذف‌شده از زمینه'.tr}: $omitted'),
                        ],
                        if (entries.isEmpty)
                          Padding(
                            padding: const EdgeInsets.all(24),
                            child: Text('موردی یافت نشد.'.tr),
                          ),
                        for (final row in entries)
                          Card(
                            child: Padding(
                              padding: const EdgeInsets.all(12),
                              child: Column(
                                crossAxisAlignment: CrossAxisAlignment.start,
                                children: [
                                  Row(
                                    children: [
                                      Icon(
                                        row['usable'] == false
                                            ? Icons.warning_amber
                                            : mode == 'graph'
                                            ? Icons.account_tree_outlined
                                            : Icons.fact_check_outlined,
                                      ),
                                      const SizedBox(width: 8),
                                      Expanded(
                                        child: Text(
                                          '${row['relation_type'] ?? row['kind'] ?? ''} · ${row['state'] ?? ''}',
                                        ),
                                      ),
                                    ],
                                  ),
                                  if (mode == 'graph') ...[
                                    SelectableText(
                                      _reference(row['source_ref']),
                                    ),
                                    const Icon(Icons.arrow_downward, size: 18),
                                    SelectableText(
                                      _reference(row['target_ref']),
                                    ),
                                    if (row['note'] != null)
                                      Text('${row['note']}'),
                                    for (final check
                                        in row['freshness'] as List? ?? [])
                                      Text(_reference(check)),
                                    if (context.read<AppState>().canEditProject(
                                      widget.projectId,
                                    ))
                                      Wrap(
                                        children: [
                                          TextButton(
                                            onPressed:
                                                row['state'] == 'confirmed'
                                                ? null
                                                : () =>
                                                      _review(row, 'confirmed'),
                                            child: Text('تأیید رابطه'.tr),
                                          ),
                                          TextButton(
                                            onPressed:
                                                row['state'] == 'disputed'
                                                ? null
                                                : () =>
                                                      _review(row, 'disputed'),
                                            child: Text('ثبت اختلاف'.tr),
                                          ),
                                        ],
                                      ),
                                  ] else
                                    SelectableText('${row['content'] ?? ''}'),
                                  for (final reason
                                      in row['review_reasons'] as List? ?? [])
                                    Text(
                                      '$reason',
                                      style: TextStyle(
                                        color: Theme.of(context)
                                            .colorScheme
                                            .error,
                                      ),
                                    ),
                                  for (final evidence
                                      in row['evidence'] as List? ?? [])
                                    Padding(
                                      padding: const EdgeInsets.only(top: 4),
                                      child: SelectableText(
                                        _reference(evidence),
                                        style: Theme.of(context)
                                            .textTheme
                                            .bodySmall,
                                      ),
                                    ),
                                ],
                              ),
                            ),
                          ),
                        if (mode != 'context')
                          Row(
                            mainAxisAlignment: MainAxisAlignment.spaceBetween,
                            children: [
                              TextButton(
                                onPressed: offset == 0
                                    ? null
                                    : () {
                                        offset = (offset - 50).clamp(
                                          0,
                                          1 << 30,
                                        );
                                        _load();
                                      },
                                child: Text('قبلی'.tr),
                              ),
                              TextButton(
                                onPressed: r['has_more'] != true
                                    ? null
                                    : () {
                                        offset =
                                            (r['next_offset'] as num?)
                                                ?.toInt() ??
                                            offset + 50;
                                        _load();
                                      },
                                child: Text('بعدی'.tr),
                              ),
                            ],
                          ),
                      ],
                    );
                  },
                ),
        ),
      ],
    ),
  );
}

/// Native graph view works on Android and web without exposing project data to an external renderer.
class KnowledgeGraphCanvas extends StatelessWidget {
  const KnowledgeGraphCanvas({
    super.key,
    required this.edges,
    required this.onNodeTap,
  });
  final List<Map> edges;
  final ValueChanged<Map<String, dynamic>> onNodeTap;
  static String _key(Map ref) => jsonEncode(
    Map.fromEntries(
      ref.entries.toList()..sort((a, b) => '${a.key}'.compareTo('${b.key}')),
    ),
  );
  static const _referenceLabels = {
    'file_id': 'مدرک',
    'task_id': 'تسک',
    'memory_id': 'حافظه',
    'comment_id': 'کامنت',
    'commitment_id': 'تعهد',
    'transmittal_id': 'ترنسمیتال',
  };
  static String _label(Map ref) => _referenceLabels.entries
      .firstWhere((entry) => ref.containsKey(entry.key))
      .value
      .tr;
  static String _id(Map ref) => _referenceLabels.keys
      .where(ref.containsKey)
      .map((key) => '${ref[key]}')
      .first;
  @override
  Widget build(BuildContext context) {
    final nodes = <String, Map<String, dynamic>>{};
    final labels = <String, String>{};
    for (final edge in edges) {
      for (final side in ['source', 'target']) {
        final value = edge['${side}_ref'];
        if (value is Map) {
          final key = _key(value);
          nodes[key] = Map<String, dynamic>.from(value);
          final label = edge['${side}_label'];
          if (label is String && label.trim().isNotEmpty) labels[key] = label;
        }
      }
    }
    final positions = <String, Offset>{};
    final size = Size(
      math.max(900, nodes.length * 35).toDouble(),
      math.max(700, nodes.length * 28).toDouble(),
    );
    var index = 0;
    for (final key in nodes.keys) {
      final angle = 2 * math.pi * index++ / math.max(1, nodes.length);
      positions[key] = Offset(
        size.width / 2 + (size.width / 2 - 130) * math.cos(angle),
        size.height / 2 + (size.height / 2 - 80) * math.sin(angle),
      );
    }
    final theme = Theme.of(context);
    return ClipRect(
      child: InteractiveViewer(
        constrained: false,
        minScale: 0.2,
        maxScale: 3,
        boundaryMargin: const EdgeInsets.all(200),
        child: SizedBox(
          width: size.width,
          height: size.height,
          child: Stack(
            children: [
              Positioned.fill(
                child: CustomPaint(
                  painter: _KnowledgeEdgesPainter(
                    edges,
                    positions,
                    theme.colorScheme.outline,
                    theme.colorScheme.error,
                  ),
                ),
              ),
              for (final entry in nodes.entries)
                Positioned(
                  left: positions[entry.key]!.dx - 85,
                  top: positions[entry.key]!.dy - 45,
                  width: 170,
                  height: 90,
                  child: Semantics(
                    button: true,
                    label: entry.value.toString(),
                    child: Card(
                      color: theme.colorScheme.surfaceContainerHighest,
                      child: InkWell(
                        onTap: () => onNodeTap(entry.value),
                        child: Padding(
                          padding: const EdgeInsets.all(8),
                          child: Column(
                            mainAxisAlignment: MainAxisAlignment.center,
                            children: [
                              Text(
                                labels[entry.key] ?? _label(entry.value),
                                maxLines: 2,
                                overflow: TextOverflow.ellipsis,
                                style: theme.textTheme.labelMedium,
                              ),
                              Text(
                                '${_id(entry.value)} · v${entry.value['version'] ?? ''}',
                                maxLines: 1,
                                overflow: TextOverflow.ellipsis,
                                textDirection: TextDirection.ltr,
                                style: theme.textTheme.bodySmall,
                              ),
                            ],
                          ),
                        ),
                      ),
                    ),
                  ),
                ),
            ],
          ),
        ),
      ),
    );
  }
}

class _KnowledgeEdgesPainter extends CustomPainter {
  _KnowledgeEdgesPainter(
    this.edges,
    this.positions,
    this.color,
    this.errorColor,
  );
  final List<Map> edges;
  final Map<String, Offset> positions;
  final Color color, errorColor;
  @override
  void paint(Canvas canvas, Size size) {
    for (final edge in edges) {
      if (edge['source_ref'] is! Map || edge['target_ref'] is! Map) continue;
      final start =
          positions[KnowledgeGraphCanvas._key(edge['source_ref'] as Map)];
      final end =
          positions[KnowledgeGraphCanvas._key(edge['target_ref'] as Map)];
      if (start == null || end == null) continue;
      final delta = end - start;
      if (delta.distance == 0) continue;
      final paint = Paint()
        ..color = edge['usable'] == false ? errorColor : color
        ..strokeWidth = 1.5;
      final unit = delta / delta.distance;
      final a = start + unit * 40, b = end - unit * 40;
      canvas.drawLine(a, b, paint);
      final normal = Offset(-unit.dy, unit.dx);
      final arrow = Path()
        ..moveTo(b.dx, b.dy)
        ..lineTo(
          (b - unit * 10 + normal * 5).dx,
          (b - unit * 10 + normal * 5).dy,
        )
        ..lineTo(
          (b - unit * 10 - normal * 5).dx,
          (b - unit * 10 - normal * 5).dy,
        )
        ..close();
      canvas.drawPath(arrow, paint);
      final label = TextPainter(
        text: TextSpan(
          text: '${edge['relation_type']}',
          style: TextStyle(
            color: paint.color,
            fontSize: 11,
            backgroundColor: const Color(0xffeeeeee),
          ),
        ),
        textDirection: TextDirection.ltr,
      )..layout(maxWidth: 130);
      label.paint(canvas, (a + b) / 2 - Offset(label.width / 2, label.height));
    }
  }

  @override
  bool shouldRepaint(covariant _KnowledgeEdgesPainter oldDelegate) =>
      oldDelegate.edges != edges ||
      oldDelegate.positions != positions ||
      oldDelegate.color != color ||
      oldDelegate.errorColor != errorColor;
}
