<?php
declare(strict_types=1);
/**
 * EIS - renderer widget dashboard. Definisi widget ada di tabel eis_dashboard_widgets (tipe + config JSON),
 * sehingga tata letak dashboard dapat diubah lewat data tanpa mengubah kode.
 *
 * Konteks ($ctx): eis(PDO), pdo(PDO utama), kpis(kode=>baris), byId(id=>baris), snaps(kpi_id=>snapshot periode terpilih),
 *                 type, start, end, running(bool).
 */
require_once __DIR__ . '/eis_functions.php';

function eis_short_label(string $type, string $start): string
{
    $d = new DateTimeImmutable($start);
    return match ($type) {
        'day' => $d->format('j/n'),
        'week' => 'M' . $d->format('W'),
        'quarter' => 'K' . (intdiv((int)$d->format('n') - 1, 3) + 1) . ' ' . $d->format('y'),
        'year' => $d->format('Y'),
        default => substr(EIS_MONTHS_ID[(int)$d->format('n')], 0, 3) . ' ' . $d->format('y'),
    };
}

function eis_kpi_url(string $code, array $ctx): string
{
    return 'eis_kpi.php?' . http_build_query(['code' => $code, 'pt' => $ctx['type'], 'ps' => $ctx['start']]);
}

function eis_widget_frame(string $title, string $body, ?string $link = null, ?string $linkLabel = null, string $sub = ''): string
{
    return '<article class="panel-card"><div class="panel-heading"><div><h2>' . e($title) . '</h2>' . ($sub !== '' ? '<p>' . e($sub) . '</p>' : '') . '</div>'
        . ($link ? '<a class="text-link" href="' . e($link) . '">' . e($linkLabel ?? 'Detail →') . '</a>' : '') . '</div>' . $body . '</article>';
}

/** Skor sasaran = rata-rata tertimbang capaian KPI penopang (maks 100% per KPI). */
function eis_objective_progress(PDO $eis, array $snaps): array
{
    $out = [];
    $rows = $eis->query("SELECT o.id AS oid, ok.weight_pct, k.id AS kid, k.code, k.name, k.unit
        FROM eis_objectives o JOIN eis_objective_kpis ok ON ok.objective_id = o.id JOIN eis_kpi_definitions k ON k.id = ok.kpi_id
        WHERE o.status IN ('active','draft') ORDER BY o.id, k.sort_order")->fetchAll();
    foreach ($rows as $r) {
        $s = $snaps[(int)$r['kid']] ?? null;
        $att = $s && $s['attainment_pct'] !== null ? (float)$s['attainment_pct'] : null;
        $out[(int)$r['oid']]['kpis'][] = ['code' => $r['code'], 'name' => $r['name'], 'status' => $s['status'] ?? 'none', 'att' => $att, 'w' => (float)$r['weight_pct']];
    }
    foreach ($out as $oid => &$o) {
        $num = 0.0; $den = 0.0;
        foreach ($o['kpis'] as $k) { if ($k['att'] !== null) { $num += min(100.0, $k['att']) * $k['w']; $den += $k['w']; } }
        $o['score'] = $den > 0 ? $num / $den : null;
    }
    return $out;
}

function eis_widget_kpi_card(array $w, array $ctx): string
{
    $k = $ctx['byId'][(int)$w['kpi_id']] ?? null;
    if (!$k) { return ''; }
    $s = $ctx['snaps'][(int)$k['id']] ?? null;
    $cfg = json_decode((string)$w['config'], true) ?: [];
    $status = $s['status'] ?? 'none';
    $actual = $s && $s['actual_value'] !== null ? (float)$s['actual_value'] : null;
    $target = $s && $s['target_value'] !== null ? (float)$s['target_value'] : null;
    $att = $s && $s['attainment_pct'] !== null ? (float)$s['attainment_pct'] : null;
    $paceNote = ($ctx['running'] && $k['aggregation'] === 'sum' && $target !== null) ? ' (sampai hari ini)' : '';
    $h = '<a class="eis-card kpi ' . e($status) . '" href="' . e(eis_kpi_url($k['code'], $ctx)) . '">';
    $h .= '<div class="eis-card-head"><span class="eis-kpi-name">' . e($w['title'] ?: $k['name']) . '</span>' . eis_rag($status) . '</div>';
    if (!empty($cfg['gauge'])) {
        $h .= '<div class="eis-kpi-row"><span class="eis-kpi-val">' . e(eis_fmt_value($actual, $k['unit'])) . '</span>' . eis_svg_ring($att, $status) . '</div>';
    } else {
        $h .= '<span class="eis-kpi-val">' . e(eis_fmt_value($actual, $k['unit'])) . '</span>';
    }
    $h .= eis_delta_html($s && $s['delta_pct'] !== null ? (float)$s['delta_pct'] : null, $k['direction']);
    if ($target !== null) {
        $h .= '<div class="eis-target">Target ' . e(eis_fmt_value($target, $k['unit'])) . $paceNote
            . ($att !== null ? ' · ' . number_format(min($att, 999), 0, ',', '.') . '%' : '') . '</div>'
            . '<div class="eis-bar ' . e($status) . '"><i style="width:' . (int)round(min(100, max(0, (float)$att))) . '%"></i></div>';
    } else {
        $h .= '<div class="eis-target">Tanpa target</div>';
    }
    return $h . '</a>';
}

function eis_widget_trend(array $w, array $ctx): string
{
    $cfg = json_decode((string)$w['config'], true) ?: [];
    $eis = $ctx['eis'];
    $k = $w['kpi_id'] ? ($ctx['byId'][(int)$w['kpi_id']] ?? null) : null;
    $unit = $k['unit'] ?? 'count';
    if (($cfg['view'] ?? '') === 'v_eis_daily_revenue') {
        $days = max(7, min(180, (int)($cfg['days'] ?? 60)));
        $to = min($ctx['end'], date('Y-m-d'));
        $from = date('Y-m-d', strtotime("$to -" . ($days + 5) . ' days'));
        $st = $eis->prepare('SELECT full_date, revenue FROM v_eis_daily_revenue WHERE full_date BETWEEN ? AND ? ORDER BY full_date');
        $st->execute([$from, $to]);
        $vals = $st->fetchAll();
        $rows = []; $win = [];
        foreach ($vals as $r) {
            $win[] = (float)$r['revenue']; if (count($win) > 7) { array_shift($win); }
            $rows[] = [date('j/n', strtotime($r['full_date'])), (float)$r['revenue'], count($win) === 7 ? array_sum($win) / 7 : null];
        }
        $rows = array_slice($rows, -$days);
        $body = '<div class="mis-chart-wrap">' . eis_svg_line($rows, 'rupiah', 'Tren omzet harian') . '</div>'
            . '<div class="mis-chart-legend"><span><i class="legend-dot"></i>Omzet harian</span><span><i class="legend-dot" style="background:#5b3df5"></i>Rata-rata 7 hari</span></div>';
        return eis_widget_frame($w['title'] ?: 'Tren omzet', $body, $k ? eis_kpi_url($k['code'], $ctx) : null);
    }
    if (!$k) { return ''; }
    $st = $eis->prepare("SELECT period_start, actual_value FROM eis_kpi_snapshots WHERE kpi_id = ? AND period_type = ? AND slice_type = 'all'
                         AND period_start <= ? AND actual_value IS NOT NULL ORDER BY period_start DESC LIMIT 12");
    $st->execute([$k['id'], $ctx['type'], $ctx['start']]);
    $rows = array_reverse(array_map(static fn($r) => [eis_short_label($ctx['type'], $r['period_start']), (float)$r['actual_value']], $st->fetchAll()));
    return eis_widget_frame($w['title'] ?: $k['name'], '<div class="mis-chart-wrap">' . eis_svg_line($rows, $unit, $k['name']) . '</div>', eis_kpi_url($k['code'], $ctx));
}

/** Baris irisan (slice) untuk KPI pada bulan yang memuat periode terpilih. */
function eis_slice_rows(PDO $eis, int $kpiId, string $slice, string $start, string $order = 'DESC', int $limit = 8): array
{
    $ms = eis_period_bounds('month', $start)[0];
    $order = $order === 'ASC' ? 'ASC' : 'DESC';
    $st = $eis->prepare("SELECT slice_key, actual_value FROM eis_kpi_snapshots WHERE kpi_id = ? AND period_type = 'month' AND period_start = ?
                         AND slice_type = ? AND actual_value IS NOT NULL ORDER BY actual_value $order LIMIT " . (int)$limit);
    $st->execute([$kpiId, $ms, $slice]);
    return $st->fetchAll();
}

function eis_hbars(array $rows, string $unit): string
{
    if (!$rows) { return '<div class="mis-empty-inline">Belum ada data irisan untuk periode ini.</div>'; }
    $max = max(1e-9, max(array_map(static fn($r) => abs((float)$r['v']), $rows)));
    $h = '<div class="mis-hbar-list">';
    foreach ($rows as $r) {
        $h .= '<div class="mis-hbar-item"><div class="mis-hbar-label"><strong>' . e($r['k']) . '</strong><b>' . e(eis_fmt_value((float)$r['v'], $unit)) . '</b></div>'
            . '<div class="mis-hbar-track"><span class="mis-hbar-fill" style="width:' . number_format(abs((float)$r['v']) / $max * 100, 1, '.', '') . '%"></span></div></div>';
    }
    return $h . '</div>';
}

function eis_widget_bar(array $w, array $ctx): string
{
    $cfg = json_decode((string)$w['config'], true) ?: [];
    $eis = $ctx['eis'];
    if (($cfg['view'] ?? '') === 'v_eis_category_monthly') {
        $ms = eis_period_bounds('month', $ctx['start'])[0];
        $st = $eis->prepare('SELECT category_name AS k, gross_margin_pct AS v FROM v_eis_category_monthly WHERE month_start = ? AND gross_margin_pct IS NOT NULL ORDER BY gross_margin_pct DESC LIMIT 8');
        $st->execute([$ms]);
        return eis_widget_frame($w['title'] ?: 'Margin per kategori', eis_hbars($st->fetchAll(), 'percent'), null, null, 'Margin kotor estimasi, ' . eis_period_label('month', $ms));
    }
    $k = $ctx['byId'][(int)$w['kpi_id']] ?? null;
    if (!$k || empty($cfg['slice'])) { return ''; }
    $rows = array_map(static fn($r) => ['k' => $r['slice_key'], 'v' => $r['actual_value']],
        eis_slice_rows($eis, (int)$k['id'], (string)$cfg['slice'], $ctx['start'], $k['direction'] === 'lower_better' ? 'ASC' : 'DESC'));
    return eis_widget_frame($w['title'] ?: $k['name'], eis_hbars($rows, $k['unit']), eis_kpi_url($k['code'], $ctx), 'Drill-down →',
        eis_period_label('month', eis_period_bounds('month', $ctx['start'])[0]));
}

function eis_widget_donut(array $w, array $ctx): string
{
    $cfg = json_decode((string)$w['config'], true) ?: [];
    $k = $ctx['byId'][(int)$w['kpi_id']] ?? null;
    if (!$k || empty($cfg['slice'])) { return ''; }
    $parts = [];
    foreach (eis_slice_rows($ctx['eis'], (int)$k['id'], (string)$cfg['slice'], $ctx['start'], 'DESC', 7) as $r) { $parts[$r['slice_key']] = (float)$r['actual_value']; }
    return eis_widget_frame($w['title'] ?: $k['name'], eis_svg_donut($parts, $k['unit']), eis_kpi_url($k['code'], $ctx), 'Detail →');
}

function eis_widget_table(array $w, array $ctx): string
{
    $cfg = json_decode((string)$w['config'], true) ?: [];
    $ids = array_merge([(int)$w['kpi_id']], array_map('intval', $cfg['extra'] ?? []));
    $h = '<div class="table-wrap"><table class="data-table" style="min-width:0"><thead><tr><th>KPI</th><th class="num">Aktual</th><th class="num">Target</th><th></th></tr></thead><tbody>';
    foreach ($ids as $id) {
        $k = $ctx['byId'][$id] ?? null;
        if (!$k) { continue; }
        $s = $ctx['snaps'][$id] ?? null;
        $h .= '<tr><td><a class="kpi-link" href="' . e(eis_kpi_url($k['code'], $ctx)) . '"><strong>' . e($k['name']) . '</strong></a></td>'
            . '<td class="num">' . e(eis_fmt_value($s && $s['actual_value'] !== null ? (float)$s['actual_value'] : null, $k['unit'])) . '</td>'
            . '<td class="num">' . e(eis_fmt_value($s && $s['target_value'] !== null ? (float)$s['target_value'] : null, $k['unit'])) . '</td>'
            . '<td>' . eis_rag($s['status'] ?? 'none') . '</td></tr>';
    }
    return eis_widget_frame($w['title'] ?: 'KPI', $h . '</tbody></table></div>');
}

function eis_widget_scorecard(array $w, array $ctx): string
{
    $cfg = json_decode((string)$w['config'], true) ?: [];
    $eis = $ctx['eis'];
    if (($cfg['group'] ?? '') === 'objective') {
        $objs = $eis->query("SELECT o.*, p.name AS perspective_name FROM eis_objectives o JOIN eis_perspectives p ON p.id = o.perspective_id
                             WHERE o.status IN ('active','draft') ORDER BY p.sort_order, o.id")->fetchAll();
        $prog = eis_objective_progress($eis, $ctx['snaps']);
        $h = '';
        foreach ($objs as $o) {
            $p = $prog[(int)$o['id']] ?? ['score' => null, 'kpis' => []];
            $h .= '<div style="padding:12px 0;border-bottom:1px solid #edf1f6"><div class="eis-kpi-row"><div><div class="eis-perspective" style="margin:0">' . e($o['perspective_name']) . '</div><strong>' . e($o['title']) . '</strong></div>'
                . '<b style="font-size:20px">' . ($p['score'] === null ? '—' : number_format($p['score'], 0, ',', '.') . '%') . '</b></div>'
                . '<div class="eis-progress" style="margin:7px 0"><i style="width:' . (int)round((float)($p['score'] ?? 0)) . '%"></i></div><div>';
            foreach ($p['kpis'] as $k) { $h .= '<span class="eis-pill" style="margin:2px 4px 2px 0">' . eis_rag($k['status']) . ' ' . e($k['name']) . '</span>'; }
            $h .= '</div></div>';
        }
        return eis_widget_frame($w['title'] ?: 'Sasaran', $h ?: '<div class="mis-empty-inline">Belum ada sasaran.</div>', 'eis_strategy.php', 'Semua sasaran →');
    }
    $h = '<div class="table-wrap"><table class="data-table eis-score"><thead><tr><th>KPI</th><th class="num">Aktual</th><th class="num">Target</th><th class="num">Capaian</th><th class="num">Perubahan</th><th></th></tr></thead><tbody>';
    $last = '';
    foreach ($ctx['kpis'] as $k) {
        if ($k['perspective_name'] !== $last) {
            $last = $k['perspective_name'];
            $h .= '<tr><td colspan="6" style="background:#faf8ff"><span class="eis-perspective" style="margin:0">' . e($last) . '</span></td></tr>';
        }
        $s = $ctx['snaps'][(int)$k['id']] ?? null;
        $d = $s && $s['delta_pct'] !== null ? (float)$s['delta_pct'] : null;
        $h .= '<tr><td><a class="kpi-link" href="' . e(eis_kpi_url($k['code'], $ctx)) . '">' . e($k['name']) . '</a></td>'
            . '<td class="num"><strong>' . e(eis_fmt_value($s && $s['actual_value'] !== null ? (float)$s['actual_value'] : null, $k['unit'])) . '</strong></td>'
            . '<td class="num">' . e(eis_fmt_value($s && $s['target_value'] !== null ? (float)$s['target_value'] : null, $k['unit'])) . '</td>'
            . '<td class="num">' . ($s && $s['attainment_pct'] !== null ? number_format(min(999, (float)$s['attainment_pct']), 0, ',', '.') . '%' : '—') . '</td>'
            . '<td class="num">' . ($d === null ? '—' : eis_delta_html($d, $k['direction'])) . '</td>'
            . '<td>' . eis_rag($s['status'] ?? 'none') . '</td></tr>';
    }
    $h .= '</tbody></table></div>';
    return eis_widget_frame($w['title'] ?: 'Scorecard', $h, null, null, 'Setiap KPI dibandingkan target dan periode sebelumnya');
}

function eis_widget_alerts(array $w, array $ctx): string
{
    $cfg = json_decode((string)$w['config'], true) ?: [];
    $limit = max(1, min(20, (int)($cfg['limit'] ?? 8)));
    $rows = $ctx['eis']->query("SELECT * FROM eis_alerts WHERE status IN ('open','acknowledged')
        ORDER BY FIELD(severity,'critical','high','warning','info'), raised_at DESC LIMIT $limit")->fetchAll();
    $total = (int)$ctx['eis']->query("SELECT COUNT(*) FROM eis_alerts WHERE status IN ('open','acknowledged')")->fetchColumn();
    $h = '';
    foreach ($rows as $a) {
        $h .= '<div class="eis-alert"><span class="sev ' . e(eis_severity_tone($a['severity'])) . '">' . e($a['severity']) . '</span><div><b>' . e($a['title']) . '</b><small>' . e(mb_strimwidth((string)$a['message'], 0, 140, '…')) . '</small></div></div>';
    }
    if (!$h) { $h = '<div class="mis-empty-inline">Tidak ada peringatan terbuka.</div>'; }
    return eis_widget_frame($w['title'] ?: 'Peringatan', $h, 'eis_alerts.php', ($total > $limit ? 'Semua ' . $total . ' →' : 'Kelola →'));
}

function eis_widget_briefing(array $w, array $ctx): string
{
    $cfg = json_decode((string)$w['config'], true) ?: [];
    $type = in_array($cfg['period'] ?? 'week', ['day', 'week', 'month', 'quarter'], true) ? $cfg['period'] : 'week';
    $st = $ctx['eis']->prepare("SELECT * FROM eis_briefings WHERE period_type = ? AND status = 'published' ORDER BY period_start DESC, id DESC LIMIT 1");
    $st->execute([$type]);
    $b = $st->fetch();
    if (!$b) { return eis_widget_frame($w['title'] ?: 'Ringkasan', '<div class="mis-empty-inline">Ringkasan belum disusun. Jalankan <code>php eis_cron.php kpi</code>.</div>'); }
    $h = '<div class="eis-brief"><p>' . e($b['summary_text']) . '</p>';
    $hl = json_decode((string)$b['highlights'], true) ?: [];
    if ($hl) { $h .= '<ul>'; foreach ($hl as $x) { $h .= '<li class="' . e($x['tone'] ?? '') . '">' . e($x['text'] ?? '') . '</li>'; } $h .= '</ul>'; }
    foreach (json_decode((string)$b['risks'], true) ?: [] as $r) { $h .= '<div class="eis-risk">⚠ ' . e($r) . '</div>'; }
    $h .= '<small class="muted" style="display:block;margin-top:8px">Disusun otomatis ' . e(fmt_dt($b['published_at'] ?? $b['created_at'])) . '</small></div>';
    return eis_widget_frame($w['title'] ?: 'Ringkasan', $h);
}

function eis_widget_initiatives(array $w, array $ctx): string
{
    $cfg = json_decode((string)$w['config'], true) ?: [];
    $statuses = array_values(array_intersect($cfg['status'] ?? ['planned', 'in_progress', 'blocked'], ['planned', 'in_progress', 'done', 'blocked', 'cancelled']));
    if (!$statuses) { $statuses = ['planned', 'in_progress', 'blocked']; }
    $in = implode(',', array_fill(0, count($statuses), '?'));
    $st = $ctx['eis']->prepare("SELECT i.*, o.code AS ocode FROM eis_initiatives i JOIN eis_objectives o ON o.id = i.objective_id
                                WHERE i.status IN ($in) ORDER BY i.due_date IS NULL, i.due_date LIMIT 8");
    $st->execute($statuses);
    $h = '';
    foreach ($st->fetchAll() as $i) {
        $h .= '<div class="eis-alert"><div style="flex:1;min-width:0"><b>' . e($i['title']) . '</b><small>' . e($i['ocode']) . ' · ' . e(['planned' => 'Direncanakan', 'in_progress' => 'Berjalan', 'done' => 'Selesai', 'blocked' => 'Terhambat', 'cancelled' => 'Batal'][$i['status']])
            . ($i['due_date'] ? ' · tenggat ' . e(date('d M Y', strtotime($i['due_date']))) : '') . '</small>'
            . '<div class="eis-progress" style="margin-top:6px"><i style="width:' . (int)$i['progress_pct'] . '%"></i></div></div></div>';
    }
    return eis_widget_frame($w['title'] ?: 'Inisiatif', $h ?: '<div class="mis-empty-inline">Tidak ada inisiatif.</div>', 'eis_strategy.php', 'Kelola →');
}

function eis_widget_render(array $w, array $ctx): string
{
    try {
        return match ($w['widget_type']) {
            'kpi_card', 'gauge' => eis_widget_kpi_card($w, $ctx),
            'trend_line' => eis_widget_trend($w, $ctx),
            'bar' => eis_widget_bar($w, $ctx),
            'donut' => eis_widget_donut($w, $ctx),
            'table' => eis_widget_table($w, $ctx),
            'scorecard' => eis_widget_scorecard($w, $ctx),
            'alert_list' => eis_widget_alerts($w, $ctx),
            'briefing' => eis_widget_briefing($w, $ctx),
            'initiative_list' => eis_widget_initiatives($w, $ctx),
            default => '',
        };
    } catch (Throwable $e) {
        return '<article class="panel-card"><div class="mis-empty-inline">Widget tidak dapat ditampilkan' . (neo_config('debug') ? ': ' . e($e->getMessage()) : '.') . '</div></article>';
    }
}
