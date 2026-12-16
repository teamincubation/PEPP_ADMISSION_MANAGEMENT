<?php
/**
 * PEPP ERP — HRMS Holiday Calendar & Validated CSV Import Service
 *
 * Public & festival holidays remain strictly separate from personal L/CL/SL leave balances.
 * Strictly PHP 8.0.30 compatible. Zero runtime DDL.
 */

if (!function_exists('hrms_holiday_types')) {
    function hrms_holiday_types(): array {
        return [
            'public'   => 'Public Holiday',
            'festival' => 'Festival Holiday',
            'optional' => 'Optional / Restricted Holiday',
            'company'  => 'Company Holiday',
        ];
    }
}

if (!function_exists('hrms_list_holidays')) {
    function hrms_list_holidays(PDO $pdo, array $filters = []): array {
        $w = ['1=1'];
        $p = [];

        if (!empty($filters['year'])) {
            $w[] = 'holiday_year = ?';
            $p[] = (int)$filters['year'];
        }
        $type = trim((string)($filters['holiday_type'] ?? ''));
        if (array_key_exists($type, hrms_holiday_types())) {
            $w[] = 'holiday_type = ?';
            $p[] = $type;
        }
        $status = trim((string)($filters['status'] ?? ''));
        if (in_array($status, ['active', 'inactive'], true)) {
            $w[] = 'status = ?';
            $p[] = $status;
        }
        if (isset($filters['is_paid']) && ($filters['is_paid'] === '0' || $filters['is_paid'] === '1')) {
            $w[] = 'is_paid = ?';
            $p[] = (int)$filters['is_paid'];
        }
        $q = trim((string)($filters['q'] ?? ''));
        if ($q !== '') {
            $like = '%' . $q . '%';
            $w[] = '(holiday_name LIKE ? OR COALESCE(description, \'\') LIKE ?)';
            $p[] = $like;
            $p[] = $like;
        }

        $sql = "SELECT * FROM hrms_holidays WHERE " . implode(' AND ', $w) . " ORDER BY holiday_date ASC, holiday_name ASC";
        $st = $pdo->prepare($sql);
        $st->execute($p);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['applicable_departments'] = !empty($r['applicable_departments_json'])
                ? (json_decode((string)$r['applicable_departments_json'], true) ?: [])
                : [];
            $r['applicable_categories'] = !empty($r['applicable_categories_json'])
                ? (json_decode((string)$r['applicable_categories_json'], true) ?: [])
                : [];
        }
        unset($r);
        return $rows;
    }
}

if (!function_exists('hrms_save_holiday')) {
    function hrms_save_holiday(PDO $pdo, array $input): array {
        $id = !empty($input['id']) ? (int)$input['id'] : 0;
        $date = hrms_normalize_date($input['holiday_date'] ?? '', true, 'Holiday Date');
        $year = (int)substr($date, 0, 4);
        $name = trim((string)($input['holiday_name'] ?? ''));
        $type = trim((string)($input['holiday_type'] ?? 'public'));
        $isPaid = !empty($input['is_paid']) ? 1 : 0;
        $rawStatus = trim((string)($input['status'] ?? 'active'));
        $status = in_array($rawStatus, ['active', 'inactive'], true) ? $rawStatus : 'active';
        $desc = trim((string)($input['description'] ?? ''));

        if ($name === '' || mb_strlen($name) > 150) {
            throw new InvalidArgumentException('Holiday Name is required (max 150 characters).');
        }
        if (!array_key_exists($type, hrms_holiday_types())) {
            throw new InvalidArgumentException('Invalid holiday type.');
        }

        // Duplicate prevention on same date + name (case-insensitive)
        $dup = $pdo->prepare("SELECT id FROM hrms_holidays WHERE holiday_date = ? AND LOWER(TRIM(holiday_name)) = LOWER(TRIM(?)) AND id != ? LIMIT 1");
        $dup->execute([$date, $name, $id]);
        if ($dup->fetchColumn()) {
            throw new InvalidArgumentException("Holiday \"{$name}\" on {$date} already exists.");
        }

        $depts = array_values(array_filter(array_map('trim', (array)($input['applicable_departments'] ?? []))));
        $catsAllowed = ['employee', 'intern', 'faculty_salaried'];
        $cats = array_values(array_intersect($catsAllowed, array_map('trim', (array)($input['applicable_categories'] ?? []))));

        $deptsJson = !empty($depts) ? json_encode($depts, JSON_UNESCAPED_UNICODE) : null;
        $catsJson = !empty($cats) ? json_encode($cats, JSON_UNESCAPED_UNICODE) : null;

        $before = null;
        if ($id > 0) {
            $oldSt = $pdo->prepare("SELECT * FROM hrms_holidays WHERE id = ? LIMIT 1");
            $oldSt->execute([$id]);
            $before = $oldSt->fetch(PDO::FETCH_ASSOC);
            if (!$before) {
                throw new RuntimeException('Holiday record not found.');
            }
        }

        $actor = hrms_current_actor();
        $now = date('Y-m-d H:i:s');

        if ($id > 0) {
            $pdo->prepare(
                "UPDATE hrms_holidays SET
                    holiday_date = ?, holiday_year = ?, holiday_name = ?, holiday_type = ?, is_paid = ?,
                    applicable_departments_json = ?, applicable_categories_json = ?, description = ?,
                    status = ?, updated_by_admin_id = ?, updated_at = ?
                 WHERE id = ?"
            )->execute([
                $date, $year, $name, $type, $isPaid,
                $deptsJson, $catsJson, $desc ?: null,
                $status, $actor['admin_id'], $now, $id,
            ]);
            $savedId = $id;
        } else {
            $pdo->prepare(
                "INSERT INTO hrms_holidays (
                    holiday_date, holiday_year, holiday_name, holiday_type, is_paid,
                    applicable_departments_json, applicable_categories_json, description,
                    status, created_by_admin_id, updated_by_admin_id, created_at, updated_at
                 ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            )->execute([
                $date, $year, $name, $type, $isPaid,
                $deptsJson, $catsJson, $desc ?: null,
                $status, $actor['admin_id'], $actor['admin_id'], $now, $now,
            ]);
            $savedId = (int)$pdo->lastInsertId();
        }

        $stNew = $pdo->prepare("SELECT * FROM hrms_holidays WHERE id = ? LIMIT 1");
        $stNew->execute([$savedId]);
        $after = $stNew->fetch(PDO::FETCH_ASSOC);

        hrms_log_audit($pdo, [
            'entity_type' => 'hrms_holidays',
            'entity_id'   => $savedId,
            'action_type' => $id > 0 ? 'holiday_updated' : 'holiday_created',
            'before'      => $before,
            'after'       => $after,
            'summary'     => ($id > 0 ? 'Updated' : 'Added') . " holiday \"{$name}\" on {$date}",
        ]);

        return $after ?: ['id' => $savedId];
    }
}

if (!function_exists('hrms_parse_holiday_csv_content')) {
    /**
     * Validate CSV rows against DB and within-file duplicates without writing to DB.
     */
    function hrms_parse_holiday_csv_content(PDO $pdo, string $csvContent): array {
        $csvContent = preg_replace('/^\xEF\xBB\xBF/', '', $csvContent);
        $lines = preg_split("/\r\n|\n|\r/", trim((string)$csvContent));
        if (empty($lines)) {
            throw new InvalidArgumentException('Uploaded CSV file is empty.');
        }

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $csvContent);
        rewind($handle);

        $header = fgetcsv($handle, 0, ',', '"', '\\');
        if (!$header || count($header) < 2) {
            fclose($handle);
            throw new InvalidArgumentException('Invalid CSV header. Expected columns: holiday_date,holiday_name,holiday_type,is_paid,departments,categories,description');
        }
        $normHeader = array_map(function ($h) {
            return strtolower(trim((string)$h));
        }, $header);

        $colIdx = [];
        foreach ($normHeader as $idx => $col) {
            $colIdx[$col] = $idx;
        }
        if (!isset($colIdx['holiday_date']) || !isset($colIdx['holiday_name'])) {
            fclose($handle);
            throw new InvalidArgumentException('CSV must contain "holiday_date" and "holiday_name" columns.');
        }

        $existingSt = $pdo->query("SELECT holiday_date, LOWER(TRIM(holiday_name)) AS nm FROM hrms_holidays");
        $existingMap = [];
        if ($existingSt) {
            foreach ($existingSt->fetchAll(PDO::FETCH_ASSOC) as $ex) {
                $existingMap[$ex['holiday_date'] . '|' . $ex['nm']] = true;
            }
        }

        $preview = [];
        $validRows = [];
        $seenInCsv = [];
        $rowNum = 1;
        $validTypes = array_keys(hrms_holiday_types());

        while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
            $rowNum++;
            if ($row === [null] || empty(array_filter($row, function ($c) { return trim((string)$c) !== ''; }))) {
                continue;
            }
            if ($rowNum > 302) {
                throw new InvalidArgumentException('CSV import is capped at 300 rows per upload.');
            }

            $get = function (string $key, string $default = '') use ($row, $colIdx): string {
                if (!isset($colIdx[$key])) {
                    return $default;
                }
                return trim((string)($row[$colIdx[$key]] ?? $default));
            };

            $errors = [];
            $rawDate = $get('holiday_date');
            $date = null;
            try {
                $date = hrms_normalize_date($rawDate, true, 'holiday_date');
            } catch (InvalidArgumentException $e) {
                $errors[] = $e->getMessage();
            }

            $name = $get('holiday_name');
            if ($name === '' || mb_strlen($name) > 150) {
                $errors[] = 'holiday_name is required (max 150 chars).';
            }

            $type = strtolower($get('holiday_type', 'public'));
            if ($type === '') {
                $type = 'public';
            }
            if (!in_array($type, $validTypes, true)) {
                $errors[] = "Invalid holiday_type '{$type}' (allowed: public, festival, optional, company).";
            }

            $paidRaw = strtolower($get('is_paid', '1'));
            $isPaid = in_array($paidRaw, ['1', 'true', 'yes', 'paid'], true) ? 1 : 0;
            if ($paidRaw !== '' && !in_array($paidRaw, ['0', '1', 'true', 'false', 'yes', 'no', 'paid', 'unpaid'], true)) {
                $errors[] = "Invalid is_paid '{$paidRaw}' (use 1/0 or yes/no).";
            }

            $deptsRaw = $get('departments', '');
            $depts = $deptsRaw !== '' ? array_values(array_filter(array_map('trim', preg_split('/[;|]/', $deptsRaw)))) : [];

            $catsRaw = strtolower($get('categories', ''));
            $cats = [];
            if ($catsRaw !== '') {
                foreach (preg_split('/[;|]/', $catsRaw) as $c) {
                    $c = trim($c);
                    if ($c === '') {
                        continue;
                    }
                    if (!in_array($c, ['employee', 'intern', 'faculty_salaried'], true)) {
                        $errors[] = "Invalid staff category '{$c}'.";
                    } else {
                        $cats[] = $c;
                    }
                }
            }
            $desc = $get('description', '');

            if ($date !== null && $name !== '') {
                $dupKey = $date . '|' . strtolower(trim($name));
                if (isset($existingMap[$dupKey])) {
                    $errors[] = 'Duplicate: already exists in holiday calendar.';
                } elseif (isset($seenInCsv[$dupKey])) {
                    $errors[] = 'Duplicate row inside uploaded CSV.';
                }
                $seenInCsv[$dupKey] = true;
            }

            $entry = [
                'line'                   => $rowNum,
                'holiday_date'           => $date ?? $rawDate,
                'holiday_name'           => $name,
                'holiday_type'           => $type,
                'is_paid'                => $isPaid,
                'applicable_departments' => $depts,
                'applicable_categories'  => $cats,
                'description'            => $desc,
                'valid'                  => empty($errors),
                'errors'                 => $errors,
            ];
            $preview[] = $entry;
            if (empty($errors)) {
                $validRows[] = $entry;
            }
        }

        fclose($handle);
        return [
            'preview'     => $preview,
            'valid_rows'  => $validRows,
            'total_rows'  => count($preview),
            'valid_count' => count($validRows),
            'error_count' => count($preview) - count($validRows),
        ];
    }
}

if (!function_exists('hrms_parse_holiday_csv_upload')) {
    function hrms_parse_holiday_csv_upload(PDO $pdo, array $file): array {
        if (empty($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('Please choose a valid CSV file to upload.');
        }
        $size = (int)($file['size'] ?? 0);
        if ($size <= 0 || $size > (2 * 1024 * 1024)) {
            throw new InvalidArgumentException('CSV file must be between 1 byte and 2 MB.');
        }
        $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
        if ($ext !== 'csv') {
            throw new InvalidArgumentException('Only .csv files are permitted.');
        }
        $tmp = (string)($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_file($tmp)) {
            throw new InvalidArgumentException('Uploaded temporary file is missing.');
        }
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime = $finfo ? (string)finfo_file($finfo, $tmp) : '';
            if ($finfo) {
                finfo_close($finfo);
            }
            $allowedMimes = ['text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel', 'text/x-csv'];
            if ($mime !== '' && !in_array($mime, $allowedMimes, true)) {
                throw new InvalidArgumentException("Unsupported file MIME type ({$mime}). Please upload a valid CSV text file.");
            }
        }
        $content = file_get_contents($tmp);
        if ($content === false) {
            throw new RuntimeException('Unable to read uploaded CSV file.');
        }
        return hrms_parse_holiday_csv_content($pdo, $content);
    }
}

if (!function_exists('hrms_commit_holiday_csv_rows')) {
    function hrms_commit_holiday_csv_rows(PDO $pdo, array $rows): int {
        if (empty($rows)) {
            throw new InvalidArgumentException('No valid holiday rows to import.');
        }
        $actor = hrms_current_actor();
        $now = date('Y-m-d H:i:s');
        $inserted = 0;

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $ins = $pdo->prepare(
                "INSERT INTO hrms_holidays (
                    holiday_date, holiday_year, holiday_name, holiday_type, is_paid,
                    applicable_departments_json, applicable_categories_json, description,
                    status, created_by_admin_id, updated_by_admin_id, created_at, updated_at
                 ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?, ?, ?)"
            );
            $dupChk = $pdo->prepare("SELECT id FROM hrms_holidays WHERE holiday_date = ? AND LOWER(TRIM(holiday_name)) = LOWER(TRIM(?)) LIMIT 1");

            foreach ($rows as $row) {
                $date = hrms_normalize_date($row['holiday_date'] ?? '', true, 'Holiday Date');
                $name = trim((string)($row['holiday_name'] ?? ''));
                if ($name === '') {
                    continue;
                }
                $dupChk->execute([$date, $name]);
                if ($dupChk->fetchColumn()) {
                    continue;
                }
                $type = array_key_exists($row['holiday_type'] ?? 'public', hrms_holiday_types()) ? (string)$row['holiday_type'] : 'public';
                $isPaid = !empty($row['is_paid']) ? 1 : 0;
                $depts = !empty($row['applicable_departments']) ? json_encode(array_values((array)$row['applicable_departments']), JSON_UNESCAPED_UNICODE) : null;
                $cats = !empty($row['applicable_categories']) ? json_encode(array_values((array)$row['applicable_categories']), JSON_UNESCAPED_UNICODE) : null;
                $desc = trim((string)($row['description'] ?? ''));
                $year = (int)substr($date, 0, 4);

                $ins->execute([$date, $year, $name, $type, $isPaid, $depts, $cats, $desc ?: null, $actor['admin_id'], $actor['admin_id'], $now, $now]);
                $inserted++;
            }

            if ($inserted > 0) {
                hrms_log_audit($pdo, [
                    'entity_type' => 'hrms_holidays',
                    'action_type' => 'holiday_csv_imported',
                    'after'       => ['imported_count' => $inserted],
                    'summary'     => "Imported {$inserted} holidays via CSV preview",
                ]);
            }

            if ($ownTx) {
                $pdo->commit();
            }
            return $inserted;
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
