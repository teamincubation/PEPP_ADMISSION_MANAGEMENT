<?php
/**
 * PEPP ERP — My HRMS Notifications (Staff & Admin In-App Feed)
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */
define('PEPP_SELF_SERVICE_HRMS', true);
require_once 'includes/auth.php';
require_once 'includes/hrms/hrms_ui_helpers.php';
require_once 'includes/hrms/hrms_notification_service.php';

$adminId = (int)($_SESSION['admin_id'] ?? 0);
if ($adminId <= 0 || (!is_attendance_eligible_staff($pdo) && !can_hrms_any(array_keys(hrms_permission_catalog()), $pdo))) {
    hrms_render_forbidden_page('My HRMS Notifications', []);
}

$page_title  = 'My HRMS Notifications';
$page_sub    = 'Attendance alerts, regularization decisions, and administrative corrections';
$active_page = 'my-hrms-notifications';

if (!hrms_schema_ready($pdo)) {
    hrms_render_not_migrated_notice($page_title, $active_page);
}

$inlineError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        hrms_require_post_csrf();
        $act = hrms_scalar_str($_POST['action'] ?? '');
        if ($act === 'mark_read') {
            hrms_mark_notification_read($pdo, hrms_strict_positive_int($_POST['id'] ?? 0, 'notification ID'), $adminId);
            hrms_set_flash('hrms_notif', 'ok', 'Notification marked as read.');
            hrms_redirect('my-hrms-notifications.php');
        } elseif ($act === 'mark_all_read') {
            $cnt = hrms_mark_all_notifications_read($pdo, $adminId);
            hrms_set_flash('hrms_notif', 'ok', "Marked {$cnt} notifications as read.");
            hrms_redirect('my-hrms-notifications.php');
        }
    } catch (PDOException $e) {
        $inlineError = hrms_handle_ui_post_exception($e);
    } catch (Throwable $e) {
        $inlineError = hrms_handle_ui_post_exception($e);
    }
}

$unreadOnly = hrms_scalar_str($_GET['unread_only'] ?? '') === '1';
$rawPage = hrms_scalar_str($_GET['page'] ?? '1', '1');
$page = preg_match('/^\d+\z/', $rawPage) ? max(1, (int)$rawPage) : 1;
$data = hrms_list_notifications_for_admin($pdo, $adminId, ['unread_only' => $unreadOnly ? '1' : ''], $page, 20);

include 'includes/admin_nav.php';
hrms_render_flash_banner('hrms_notif', $inlineError);
?>
<div style="max-width:960px;margin:0 auto;">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px;">
        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
            <span class="badge red">Unread: <?php echo (int)$data['unread_count']; ?></span>
            <a href="my-hrms-notifications.php" data-allow-always="1" class="btn btn-sm <?php echo !$unreadOnly ? 'btn-primary' : 'btn-outline'; ?>">All</a>
            <a href="my-hrms-notifications.php?unread_only=1" data-allow-always="1" class="btn btn-sm <?php echo $unreadOnly ? 'btn-primary' : 'btn-outline'; ?>">Unread Only</a>
        </div>
        <form method="POST" style="display:inline;">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="mark_all_read">
            <button type="submit" class="btn btn-sm btn-outline" <?php echo ((int)$data['unread_count'] === 0) ? 'disabled' : ''; ?>>
                <i class="fas fa-check-double"></i> Mark All Read
            </button>
        </form>
    </div>

    <div class="panel">
        <div class="panel-head">
            <span class="head-icon" style="background:var(--accent-soft);color:var(--accent-dark);"><i class="fas fa-bell"></i></span>
            <h2>HRMS Notifications (<?php echo (int)$data['total']; ?>)</h2>
        </div>
        <div class="panel-body">
            <?php if (empty($data['rows'])): ?>
                <p style="text-align:center;color:var(--muted-foreground);margin:20px 0;">No notifications to display.</p>
            <?php else: foreach ($data['rows'] as $n): ?>
                <div style="padding:12px 14px;border:1px solid var(--border);border-radius:12px;margin-bottom:10px;background:<?php echo (int)$n['is_read'] === 0 ? 'var(--accent-soft)' : 'var(--card)'; ?>;display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;">
                    <div style="flex:1;min-width:220px;">
                        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:4px;">
                            <span class="badge <?php echo (int)$n['is_read'] === 0 ? 'violet' : 'gray'; ?>"><?php echo hrms_e(ucfirst($n['category'])); ?></span>
                            <strong><?php echo hrms_e($n['title']); ?></strong>
                            <?php if ((int)$n['is_read'] === 0): ?><span class="badge red">New</span><?php endif; ?>
                        </div>
                        <div style="font-size:.86rem;color:var(--foreground);"><?php echo hrms_e($n['message']); ?></div>
                        <div style="font-size:.74rem;color:var(--muted-foreground);margin-top:4px;"><?php echo hrms_e($n['created_at']); ?> UTC</div>
                    </div>
                    <div style="display:flex;gap:8px;align-items:center;">
                        <?php
                        $actUrlRaw = trim((string)($n['action_url'] ?? ''));
                        if ($actUrlRaw !== '' && preg_match('#^[a-z0-9_-]+\.php(\?.*)?$#i', $actUrlRaw)): ?>
                            <a href="<?php echo hrms_e($actUrlRaw); ?>" data-allow-always="1" class="btn btn-sm btn-outline">Open</a>
                        <?php endif; ?>
                        <?php if ((int)$n['is_read'] === 0): ?>
                            <form method="POST" style="display:inline;">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="action" value="mark_read">
                                <input type="hidden" name="id" value="<?php echo (int)$n['id']; ?>">
                                <button type="submit" class="btn btn-sm btn-primary">Mark Read</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; endif; ?>
        </div>
        <?php if ($data['total_pages'] > 1): ?>
            <div class="panel-body" style="display:flex;justify-content:center;gap:6px;flex-wrap:wrap;border-top:1px solid var(--border);">
                <?php for ($i = 1; $i <= $data['total_pages']; $i++):
                    $nQs = http_build_query(array_filter(['unread_only' => $unreadOnly ? '1' : '', 'page' => $i], static function ($v) { return $v !== ''; }));
                ?>
                    <a href="?<?php echo hrms_e($nQs); ?>" data-allow-always="1" class="btn btn-sm <?php echo $i === $data['page'] ? 'btn-primary' : 'btn-outline'; ?>"><?php echo $i; ?></a>
                <?php endfor; ?>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php include 'includes/admin_footer.php';
