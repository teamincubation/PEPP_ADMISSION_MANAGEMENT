<?php
/**
 * PEPP ERP — HRMS Geofence Locations, Haversine Calculation & Individual Overrides Service
 *
 * Manages common office geofences, branch locations, radius/accuracy thresholds,
 * strict/warning enforcement modes, and effective-dated staff geofence overrides.
 * Does NOT continuously track user location or accept stale cookie coordinates.
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */

if (!function_exists('hrms_haversine_meters')) {
    function hrms_haversine_meters(float $lat1, float $lng1, float $lat2, float $lng2): float {
        $earthRadius = 6371000.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) * sin($dLat / 2)
           + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) * sin($dLng / 2);
        $c = 2 * atan2(sqrt($a), sqrt(max(0.0, 1.0 - $a)));
        return round($earthRadius * $c, 2);
    }
}

if (!function_exists('hrms_geofence_override_modes')) {
    function hrms_geofence_override_modes(): array {
        return [
            'use_default'     => 'Use Common Office Geofence',
            'assign_geofence' => 'Assigned Specific Geofence',
            'custom_radius'   => 'Custom Radius Override',
            'exempt'          => 'Exempt from Geofence Check',
        ];
    }
}

if (!function_exists('hrms_validate_lat_lng')) {
    function hrms_validate_lat_lng($rawLat, $rawLng): array {
        if (is_bool($rawLat) || is_bool($rawLng) || !is_numeric($rawLat) || !is_numeric($rawLng)) {
            throw new InvalidArgumentException('Latitude and Longitude must be valid decimal numbers.');
        }
        $lat = (float)$rawLat;
        $lng = (float)$rawLng;
        if (!is_finite($lat) || !is_finite($lng)) {
            throw new InvalidArgumentException('Latitude and Longitude must be finite decimal coordinates.');
        }
        if ($lat < -90.0 || $lat > 90.0) {
            throw new InvalidArgumentException('Latitude must be between -90 and +90 degrees.');
        }
        if ($lng < -180.0 || $lng > 180.0) {
            throw new InvalidArgumentException('Longitude must be between -180 and +180 degrees.');
        }
        if (abs($lat) < 0.00001 && abs($lng) < 0.00001) {
            throw new InvalidArgumentException('Coordinates (0, 0) are invalid. Enter the actual office latitude and longitude.');
        }
        return [round($lat, 8), round($lng, 8)];
    }
}

if (!function_exists('hrms_list_geofences')) {
    function hrms_list_geofences(PDO $pdo, array $filters = []): array {
        $w = ['1=1'];
        $p = [];
        $status = trim((string)($filters['status'] ?? ''));
        if (in_array($status, ['active', 'inactive'], true)) {
            $w[] = 'g.status = ?';
            $p[] = $status;
        }
        $sql = "SELECT g.*,
                    (SELECT COUNT(*) FROM hrms_staff_geofences sg WHERE sg.geofence_id = g.id AND sg.status = 'active') AS active_overrides_count
                FROM hrms_geofences g
                WHERE " . implode(' AND ', $w) . "
                ORDER BY g.is_default_office DESC, CASE WHEN g.status = 'active' THEN 0 ELSE 1 END, g.location_name ASC";
        $st = $pdo->prepare($sql);
        $st->execute($p);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
}

if (!function_exists('hrms_save_geofence')) {
    function hrms_save_geofence(PDO $pdo, array $input): array {
        $id = !empty($input['id']) ? (int)$input['id'] : 0;
        $code = strtoupper(trim((string)($input['fence_code'] ?? '')));
        $name = trim((string)($input['location_name'] ?? ''));
        $address = trim((string)($input['address_note'] ?? ''));
        $isDefault = !empty($input['is_default_office']) ? 1 : 0;
        $radius = (int)($input['radius_meters'] ?? 0);
        $accuracy = (int)($input['max_gps_accuracy_meters'] ?? 150);
        $mode = ($input['enforcement_mode'] ?? 'strict') === 'warning' ? 'warning' : 'strict';
        $rawStatus = trim((string)($input['status'] ?? 'active'));
        $status = in_array($rawStatus, ['active', 'inactive'], true) ? $rawStatus : 'active';

        if (!preg_match('/^[A-Z0-9][A-Z0-9_-]{1,39}$/', $code)) {
            throw new InvalidArgumentException('Geofence Code must be 2-40 uppercase letters, digits, hyphens, or underscores.');
        }
        if ($name === '' || mb_strlen($name) > 150) {
            throw new InvalidArgumentException('Location Name is required (max 150 characters).');
        }
        [$lat, $lng] = hrms_validate_lat_lng($input['latitude'] ?? '', $input['longitude'] ?? '');

        if ($radius < 10 || $radius > 50000) {
            throw new InvalidArgumentException('Geofence radius must be between 10 and 50,000 metres.');
        }
        if ($accuracy < 5 || $accuracy > 5000) {
            throw new InvalidArgumentException('GPS accuracy threshold must be between 5 and 5,000 metres.');
        }
        if ($isDefault === 1 && $status !== 'active') {
            throw new InvalidArgumentException('Common Default Office geofence must be active.');
        }

        $dup = $pdo->prepare("SELECT id FROM hrms_geofences WHERE fence_code = ? AND id != ? LIMIT 1");
        $dup->execute([$code, $id]);
        if ($dup->fetchColumn()) {
            throw new InvalidArgumentException("Geofence Code '{$code}' already exists.");
        }

        $before = null;
        if ($id > 0) {
            $oldSt = $pdo->prepare("SELECT * FROM hrms_geofences WHERE id = ? LIMIT 1");
            $oldSt->execute([$id]);
            $before = $oldSt->fetch(PDO::FETCH_ASSOC);
            if (!$before) {
                throw new RuntimeException('Geofence not found.');
            }
        }

        $actor = hrms_current_actor();
        $now = date('Y-m-d H:i:s');

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            if ($id > 0 && (int)($before['is_default_office'] ?? 0) === 1 && ($isDefault === 0 || $status !== 'active')) {
                $otherDefSt = $pdo->prepare("SELECT COUNT(*) FROM hrms_geofences WHERE is_default_office = 1 AND status = 'active' AND id != ?" . hrms_for_update_clause($pdo));
                $otherDefSt->execute([$id]);
                if ((int)$otherDefSt->fetchColumn() === 0) {
                    throw new InvalidArgumentException('Cannot remove or deactivate the sole active default office geofence. Mark another active geofence as default office first.');
                }
            }
            if ($isDefault === 1) {
                $pdo->exec("UPDATE hrms_geofences SET is_default_office = 0");
            }

            if ($id > 0) {
                $pdo->prepare(
                    "UPDATE hrms_geofences SET
                        fence_code = ?, location_name = ?, address_note = ?, is_default_office = ?,
                        latitude = ?, longitude = ?, radius_meters = ?, max_gps_accuracy_meters = ?,
                        enforcement_mode = ?, status = ?, updated_by_admin_id = ?, updated_at = ?
                     WHERE id = ?"
                )->execute([
                    $code, $name, $address ?: null, $isDefault,
                    $lat, $lng, $radius, $accuracy,
                    $mode, $status, $actor['admin_id'], $now, $id,
                ]);
                $savedId = $id;
            } else {
                $pdo->prepare(
                    "INSERT INTO hrms_geofences (
                        fence_code, location_name, address_note, is_default_office,
                        latitude, longitude, radius_meters, max_gps_accuracy_meters,
                        enforcement_mode, status, created_by_admin_id, updated_by_admin_id, created_at, updated_at
                     ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                )->execute([
                    $code, $name, $address ?: null, $isDefault,
                    $lat, $lng, $radius, $accuracy,
                    $mode, $status, $actor['admin_id'], $actor['admin_id'], $now, $now,
                ]);
                $savedId = (int)$pdo->lastInsertId();
            }

            $stNew = $pdo->prepare("SELECT * FROM hrms_geofences WHERE id = ? LIMIT 1");
            $stNew->execute([$savedId]);
            $after = $stNew->fetch(PDO::FETCH_ASSOC);

            hrms_log_audit($pdo, [
                'entity_type' => 'hrms_geofences',
                'entity_id'   => $savedId,
                'action_type' => $id > 0 ? 'geofence_updated' : 'geofence_created',
                'before'      => $before,
                'after'       => $after,
                'latitude'    => $lat,
                'longitude'   => $lng,
                'summary'     => ($id > 0 ? 'Updated' : 'Created') . " geofence {$code} ({$name}, {$radius}m, {$mode})",
            ]);

            if ($ownTx) {
                $pdo->commit();
            }
            return $after ?: ['id' => $savedId];
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

if (!function_exists('hrms_list_staff_geofence_overrides')) {
    function hrms_list_staff_geofence_overrides(PDO $pdo, array $filters = []): array {
        $w = ['1=1'];
        $p = [];
        if (!empty($filters['employee_id'])) {
            $w[] = 'sg.employee_id = ?';
            $p[] = (int)$filters['employee_id'];
        }
        $sql = "SELECT sg.*, e.employee_id AS emp_code, e.full_name, e.application_for, e.department,
                       g.fence_code, g.location_name, g.radius_meters AS base_radius_meters
                FROM hrms_staff_geofences sg
                INNER JOIN employees e ON e.id = sg.employee_id
                LEFT JOIN hrms_geofences g ON g.id = sg.geofence_id
                WHERE " . implode(' AND ', $w) . "
                ORDER BY CASE WHEN sg.status = 'active' THEN 0 ELSE 1 END, sg.effective_from DESC, sg.id DESC";
        $st = $pdo->prepare($sql);
        $st->execute($p);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
}

if (!function_exists('hrms_save_staff_geofence_override')) {
    function hrms_save_staff_geofence_override(PDO $pdo, array $input): array {
        $employeeId = (int)($input['employee_id'] ?? 0);
        $mode = trim((string)($input['override_mode'] ?? 'use_default'));
        $geofenceId = !empty($input['geofence_id']) ? (int)$input['geofence_id'] : null;
        $customRadius = ($input['custom_radius_meters'] ?? '') !== '' ? (int)$input['custom_radius_meters'] : null;
        $from = hrms_normalize_date($input['effective_from'] ?? '', true, 'Effective From');
        $to = hrms_normalize_date($input['effective_to'] ?? null, false, 'Effective To');
        $remarks = trim((string)($input['remarks'] ?? ''));

        if ($employeeId <= 0) {
            throw new InvalidArgumentException('Select a valid employee.');
        }
        if (!array_key_exists($mode, hrms_geofence_override_modes())) {
            throw new InvalidArgumentException('Invalid geofence override mode.');
        }
        if ($to !== null && $to < $from) {
            throw new InvalidArgumentException('Effective To date cannot precede Effective From date.');
        }

        $empSt = $pdo->prepare("SELECT id, employee_id, full_name FROM employees WHERE id = ? LIMIT 1");
        $empSt->execute([$employeeId]);
        $emp = $empSt->fetch(PDO::FETCH_ASSOC);
        if (!$emp) {
            throw new RuntimeException('Selected employee not found.');
        }

        if ($mode === 'assign_geofence') {
            if ($geofenceId === null || $geofenceId <= 0) {
                throw new InvalidArgumentException('Please select a specific geofence location for Assigned Geofence mode.');
            }
            $gChk = $pdo->prepare("SELECT id, status FROM hrms_geofences WHERE id = ? LIMIT 1");
            $gChk->execute([$geofenceId]);
            $gRow = $gChk->fetch(PDO::FETCH_ASSOC);
            if (!$gRow || $gRow['status'] !== 'active') {
                throw new InvalidArgumentException('Selected geofence must exist and be active.');
            }
        } elseif ($mode === 'custom_radius') {
            if ($customRadius === null || $customRadius < 10 || $customRadius > 50000) {
                throw new InvalidArgumentException('Custom radius must be between 10 and 50,000 metres.');
            }
            if ($geofenceId !== null) {
                $gChk = $pdo->prepare("SELECT id FROM hrms_geofences WHERE id = ? AND status = 'active' LIMIT 1");
                $gChk->execute([$geofenceId]);
                if (!$gChk->fetchColumn()) {
                    throw new InvalidArgumentException('Selected base geofence must be active.');
                }
            }
        } elseif ($mode === 'exempt') {
            $geofenceId = null;
            $customRadius = null;
        } else {
            $geofenceId = null;
            $customRadius = null;
        }

        $actor = hrms_current_actor();
        $now = date('Y-m-d H:i:s');

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            // Prevent overlapping active geofence overrides
            $exSt = $pdo->prepare("SELECT id, effective_from, effective_to FROM hrms_staff_geofences WHERE employee_id = ? AND status = 'active'" . hrms_for_update_clause($pdo));
            $exSt->execute([$employeeId]);
            foreach ($exSt->fetchAll(PDO::FETCH_ASSOC) as $ex) {
                if (hrms_intervals_overlap($from, $to, (string)$ex['effective_from'], $ex['effective_to'] ?: null)) {
                    throw new InvalidArgumentException(
                        "Active geofence override already exists for overlapping dates ({$ex['effective_from']} to " . ($ex['effective_to'] ?? 'Ongoing') . "). Deactivate it first."
                    );
                }
            }

            $pdo->prepare(
                "INSERT INTO hrms_staff_geofences (
                    employee_id, geofence_id, override_mode, custom_radius_meters,
                    effective_from, effective_to, remarks, status, created_by_admin_id, created_at, updated_at
                 ) VALUES (?, ?, ?, ?, ?, ?, ?, 'active', ?, ?, ?)"
            )->execute([$employeeId, $geofenceId, $mode, $customRadius, $from, $to, $remarks ?: null, $actor['admin_id'], $now, $now]);
            $newId = (int)$pdo->lastInsertId();

            hrms_log_audit($pdo, [
                'entity_type' => 'hrms_staff_geofences',
                'entity_id'   => $newId,
                'employee_id' => $employeeId,
                'action_type' => 'geofence_override_created',
                'after'       => [
                    'employee_id'          => $employeeId,
                    'geofence_id'          => $geofenceId,
                    'override_mode'        => $mode,
                    'custom_radius_meters' => $customRadius,
                    'effective_from'       => $from,
                    'effective_to'         => $to,
                ],
                'summary'     => "Configured geofence override ({$mode}) for {$emp['full_name']} ({$emp['employee_id']}) from {$from}",
            ]);

            if ($ownTx) {
                $pdo->commit();
            }
            return ['id' => $newId];
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return ['id' => $newId];
    }
}

if (!function_exists('hrms_deactivate_staff_geofence_override')) {
    function hrms_deactivate_staff_geofence_override(PDO $pdo, int $override_id): void {
        $st = $pdo->prepare("SELECT * FROM hrms_staff_geofences WHERE id = ? LIMIT 1");
        $st->execute([$override_id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException('Staff geofence override not found.');
        }
        $now = date('Y-m-d H:i:s');
        $pdo->prepare("UPDATE hrms_staff_geofences SET status = 'inactive', updated_at = ? WHERE id = ?")
            ->execute([$now, $override_id]);

        hrms_log_audit($pdo, [
            'entity_type' => 'hrms_staff_geofences',
            'entity_id'   => $override_id,
            'employee_id' => (int)$row['employee_id'],
            'action_type' => 'geofence_override_deactivated',
            'before'      => $row,
            'after'       => array_merge($row, ['status' => 'inactive']),
            'summary'     => "Deactivated geofence override #{$override_id}",
        ]);
    }
}
