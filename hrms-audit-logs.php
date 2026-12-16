<?php
/**
 * PEPP ERP — HRMS Immutable Audit Logs & Attendance Event Timeline Viewer (Phase 3)
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */
require_once 'includes/auth.php';
require_hrms_any_permission(['can_manage_attendance_settings', 'can_manage_attendance'], 'HRMS Audit Logs');

$page_title  = 'HRMS Audit Logs';
$page_sub    = 'Append-only administrative audit logs and immutable attendance event timeline';
$active_page = 'hrms-audit';

require_once 'includes/hrms/hrms_ui_helpers.php';
if (!hrms_schema_ready($pdo)) {
    hrms_render_not_migrated_notice($page_title, $active_page);
}

require_once 'includes/hrms/hrms_staff_service.php';

$canViewGps = hrms_can_view_audit_gps($pdo);
$hasEventsTbl = hrms_phase3_schema_ready($pdo);
$tab = hrms_scalar_str($_GET['tab'] ?? 'audit', 'audit');
if ($tab === 'events' && !$hasEventsTbl) {
    $tab = 'audit';
}

$rawEmpId = hrms_scalar_str($_GET['employee_id'] ?? '');
$employeeId = ($rawEmpId !== '' && preg_match('/^\d+\z/', $rawEmpId)) ? (int)$rawEmpId : 0;
$actionFilter = hrms_scalar_str($_GET['action_type'] ?? '');
$fromDateRaw = hrms_scalar_str($_GET['from_date'] ?? '');
$toDateRaw = hrms_scalar_str($_GET['to_date'] ?? '');
$fromDate = '';
$toDate = '';
$inlineError = '';
try {
    $fromDate = $fromDateRaw !== '' ? (hrms_normalize_date($fromDateRaw, false, 'From Date') ?: '') : '';
    $toDate = $toDateRaw !== '' ? (hrms_normalize_date($toDateRaw, false, 'To Date') ?: '') : '';
} catch (InvalidArgumentException $e) {
    $inlineError = $e->getMessage();
}
$rawAuditPage = hrms_scalar_str($_GET['page'] ?? '1', '1');
$page = preg_match('/^\d+\z/', $rawAuditPage) ? max(1, (int)$rawAuditPage) : 1;
$perPage = 25;

$empOpts = hrms_list_active_employees_options($pdo, false);

$rows = [];
$total = 0;
$totalPages = 1;

if ($tab === 'events') {
    $w = ['1=1'];
    $p = [];
    if ($employeeId > 0) { $w[] = 'ev.employee_id = ?'; $p[] = $employeeId; }
    if ($actionFilter !== '') { $w[] = 'ev.event_type = ?'; $p[] = $actionFilter; }
    if ($fromDate !== '') { $w[] = 'ev.attendance_date >= ?'; $p[] = $fromDate; }
    if ($toDate !== '') { $w[] = 'ev.attendance_date <= ?'; $p[] = $toDate; }
    $whereSql = implode(' AND ', $w);
    $cntSt = $pdo->prepare("SELECT COUNT(*) FROM hrms_attendance_events ev WHERE {$whereSql}");
    $cntSt->execute($p);
    $total = (int)$cntSt->fetchColumn();
    $totalPages = max(1, (int)ceil($total / $perPage));
    if ($page > $totalPages) { $page = $totalPages; }
    $offset = ($page - 1) * $perPage;
    $st = $pdo->prepare(
        "SELECT ev.*, e.employee_id AS emp_code, e.full_name, g.location_name AS geofence_name
         FROM hrms_attendance_events ev
         INNER JOIN employees e ON e.id = ev.employee_id
         LEFT JOIN hrms_geofences g ON g.id = ev.geofence_id
         WHERE {$whereSql}
         ORDER BY ev.event_at_utc DESC, ev.id DESC
         LIMIT {$perPage} OFFSET {$offset}"
    );
    $st->execute($p);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
} else {
    $w = ['1=1'];
    $p = [];
    if ($employeeId > 0) { $w[] = 'al.employee_id = ?'; $p[] = $employeeId; }
    if ($actionFilter !== '') { $w[] = 'al.action_type LIKE ?'; $p[] = '%' . $actionFilter . '%'; }
    if ($fromDate !== '') { $w[] = 'al.created_at >= ?'; $p[] = $fromDate . ' 00:00:00'; }
    if ($toDate !== '') { $w[] = 'al.created_at <= ?'; $p[] = $toDate . ' 23:59:59'; }
    $whereSql = implode(' AND ', $w);
    $cntSt = $pdo->prepare("SELECT COUNT(*) FROM hrms_audit_logs al WHERE {$whereSql}");
    $cntSt->execute($p);
    $total = (int)$cntSt->fetchColumn();
    $totalPages = max(1, (int)ceil($total / $perPage));
    if ($page > $totalPages) { $page = $totalPages; }
    $offset = ($page - 1) * $perPage;
    $st = $pdo->prepare(
        "SELECT al.*, e.employee_id AS emp_code, e.full_name
         FROM hrms_audit_logs al
         LEFT JOIN employees e ON e.id = al.employee_id
         WHERE {$whereSql}
         ORDER BY al.id DESC
         LIMIT {$perPage} OFFSET {$offset}"
    );
    $st->execute($p);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
}

include 'includes/admin_nav.php';
hrms_render_flash_banner('hrms_aud', $inlineError);
?>

<div style="display:flex;gap:8px;margin-bottom:14px;flex-wrap:wrap;">
    <a href="hrms-audit-logs.php?tab=audit" data-allow-always="1" class="btn btn-sm <?php echo $tab==='audit'?'btn-primary':'btn-outline'; ?>"><i class="fas fa-shield-halved"></i> Administrative Audit Log</a>
    <?php if ($hasEventsTbl): ?>
        <a href="hrms-audit-logs.php?tab=events" data-allow-always="1" class="btn btn-sm <?php echo $tab==='events'?'btn-primary':'btn-outline'; ?>"><i class="fas fa-stream"></i> Attendance Event Timeline</a>
    <?php endif; ?>
</div>

<form method="GET" class="filter-bar" style="margin-bottom:14px;">
    <input type="hidden" name="tab" value="<?php echo hrms_e($tab); ?>">
    <div class="field"><label>Employee</label>
        <select name="employee_id">
            <option value="">All Staff</option>
            <?php foreach ($empOpts as $eo): ?>
                <option value="<?php echo (int)$eo['id']; ?>" <?php echo $employeeId===(int)$eo['id']?'selected':''; ?>><?php echo hrms_e($eo['full_name']); ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field"><label>Action / Event Type</label><input type="text" name="action_type" value="<?php echo hrms_e($actionFilter); ?>" placeholder="e.g. CHECK_IN or correction"></div>
    <div class="field"><label>From</label><input type="date" name="from_date" value="<?php echo hrms_e($fromDate); ?>"></div>
    <div class="field"><label>To</label><input type="date" name="to_date" value="<?php echo hrms_e($toDate); ?>"></div>
    <div style="display:flex;gap:8px;align-items:flex-end;">
        <button type="submit" data-allow-always="1" class="btn btn-sm btn-primary">Filter</button>
        <a href="hrms-audit-logs.php?tab=<?php echo rawurlencode($tab); ?>" data-allow-always="1" class="btn btn-sm btn-outline">Reset</a>
    </div>
</form>

<div class="panel">
    <div class="panel-head">
        <span class="head-icon" style="background:var(--accent-soft);color:var(--accent-dark);"><i class="fas fa-shield-halved"></i></span>
        <h2><?php echo $tab === 'events' ? 'Immutable Attendance Events' : 'HRMS Audit Logs'; ?> (<?php echo $total; ?>)</h2>
    </div>
    <div class="panel-body flush table-wrap">
        <?php if ($tab === 'events'): ?>
            <table class="data-table">
                <thead>
                    <tr><th>#</th><th>Date</th><th>Employee</th><th>Event</th><th>Local Time</th><th>UTC</th><th>Actor</th><th>Source</th><th>Location / Meta</th></tr>
                </thead>
                <tbody>
                <?php if (empty($rows)): ?>
                    <tr><td colspan="9" style="text-align:center;padding:24px;color:var(--muted-foreground);">No attendance events logged yet.</td></tr>
                <?php else: foreach ($rows as $r): ?>
                    <tr>
                        <td>#<?php echo (int)$r['id']; ?></td>
                        <td><?php echo hrms_e($r['attendance_date']); ?></td>
                        <td><strong><?php echo hrms_e($r['full_name']); ?></strong> (<?php echo hrms_e($r['emp_code']); ?>)</td>
                        <td><span class="badge blue"><?php echo hrms_e($r['event_type']); ?></span></td>
                        <td><?php echo hrms_e($r['event_at_local']); ?></td>
                        <td><?php echo hrms_e($r['event_at_utc']); ?></td>
                        <td><?php echo hrms_e($r['actor_username'] ?: 'System'); ?></td>
                        <td><?php echo hrms_e($r['source']); ?></td>
                        <td style="font-size:.76rem;">
                            <?php if ($canViewGps && $r['latitude'] !== null): ?>
                                <?php echo hrms_e($r['geofence_name'] ?: 'GPS'); ?> (<?php echo hrms_e($r['latitude'] . ',' . $r['longitude']); ?>, d=<?php echo hrms_e($r['distance_meters'] ?? '—'); ?>m)
                            <?php else: ?>
                                <?php echo hrms_e($r['geofence_name'] ?: '—'); ?>
                            <?php endif; ?>
                            <?php
                            if (!empty($r['metadata_json'])) {
                                $metaRaw = json_decode((string)$r['metadata_json'], true);
                                $metaStr = is_array($metaRaw)
                                    ? (string)json_encode(hrms_redact_sensitive_location_data($metaRaw, $canViewGps), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                                    : (string)hrms_redact_sensitive_location_data((string)$r['metadata_json'], $canViewGps);
                                echo '<div style="font-size:.71rem;color:var(--muted-foreground);max-width:260px;overflow-wrap:anywhere;">' . hrms_e($metaStr) . '</div>';
                            }
                            ?>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        <?php else: ?>
            <table class="data-table">
                <thead>
                    <tr><th>#</th><th>Timestamp</th><th>Entity</th><th>Action</th><th>Actor</th><th>Employee</th><th>Reason / Diff</th></tr>
                </thead>
                <tbody>
                <?php if (empty($rows)): ?>
                    <tr><td colspan="7" style="text-align:center;padding:24px;color:var(--muted-foreground);">No audit entries found.</td></tr>
                <?php else: foreach ($rows as $r): ?>
                    <tr>
                        <td>#<?php echo (int)$r['id']; ?></td>
                        <td style="font-size:.78rem;"><?php echo hrms_e($r['created_at']); ?></td>
                        <td style="font-size:.78rem;"><code><?php echo hrms_e($r['entity_type']); ?></code> #<?php echo hrms_e($r['entity_id'] ?? '—'); ?></td>
                        <td><span class="badge violet"><?php echo hrms_e($r['action_type']); ?></span></td>
                        <td style="font-size:.78rem;"><?php echo hrms_e($r['actor_username']); ?> (<?php echo hrms_e($r['actor_role']); ?>)</td>
                        <td style="font-size:.78rem;"><?php echo !empty($r['full_name']) ? hrms_e($r['full_name']) : '—'; ?></td>
                        <td style="font-size:.76rem;max-width:340px;overflow-wrap:anywhere;">
                            <?php if (!empty($r['reason'])): ?><strong>Reason:</strong> <?php echo hrms_e($r['reason']); ?><br><?php endif; ?>
                            <?php
                            if (!empty($r['after_json'])) {
                                $afterDec = json_decode((string)$r['after_json'], true);
                                $afterStr = is_array($afterDec)
                                    ? (string)json_encode(hrms_redact_sensitive_location_data($afterDec, $canViewGps), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                                    : (string)hrms_redact_sensitive_location_data((string)$r['after_json'], $canViewGps);
                                echo '<span>After: ' . hrms_e(mb_substr($afterStr, 0, 220)) . '</span>';
                            }
                            ?>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
    <?php if ($totalPages > 1): ?>
        <div class="panel-body" style="display:flex;justify-content:center;gap:6px;flex-wrap:wrap;">
            <?php for ($i = 1; $i <= $totalPages; $i++):
                $pQs = http_build_query(['tab'=>$tab,'employee_id'=>$employeeId,'action_type'=>$actionFilter,'from_date'=>$fromDate,'to_date'=>$toDate,'page'=>$i]);
            ?>
                <a href="?<?php echo hrms_e($pQs); ?>" data-allow-always="1" class="btn btn-sm <?php echo $i === $page ? 'btn-primary' : 'btn-outline'; ?>"><?php echo $i; ?></a>
            <?php endfor; ?>
        </div>
    <?php endif; ?>
</div>
<?php include 'includes/admin_footer.php';
