<?php
// c_dtc_list.php
require_once __DIR__ . '/../../../config/config.php';

if (!function_exists('normalizeTimeLabels')) {
    function normalizeTimeLabels($labels) {
        if (!is_array($labels)) return $labels;
        return array_map(function($l){
            $t = trim($l);
            if ($t === '24:30') return '00:30';
            if (preg_match('/^24:(\d{2})$/', $t, $m)) return '00:'.$m[1];
            return $l;
        }, $labels);
    }
}
if (!function_exists('normalizeTimeLabel')) {
    function normalizeTimeLabel($label) {
        $t = trim($label ?? '');
        if ($t === '24:30') return '00:30';
        if (preg_match('/^24:(\d{2})$/', $t, $m)) return '00:'.$m[1];
        return $label;
    }
}

header('Content-Type: application/json');

try {
    $conn = getDBConnection();
    
    // Auto-ensure critical columns to prevent Ajax 500/1054 error if migration hasn't been run yet
    static $columnsEnsured = false;
    if (!$columnsEnsured) {
        try {
            $chkMeasCp = $conn->query("SHOW COLUMNS FROM dtc_measurements LIKE 'checkpoint_id'")->fetch();
            if (!$chkMeasCp) {
                $conn->exec("ALTER TABLE dtc_measurements ADD COLUMN checkpoint_id INT DEFAULT NULL AFTER session_id");
            }
        } catch (Throwable $t) {}

        try {
            $chkRmCreated = $conn->query("SHOW COLUMNS FROM dtc_running_models LIKE 'created_at'")->fetch();
            if (!$chkRmCreated) {
                $conn->exec("ALTER TABLE dtc_running_models ADD COLUMN created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP AFTER is_active");
            }
        } catch (Throwable $t) {}

        try {
            $chkRmData = $conn->query("SHOW COLUMNS FROM dtc_running_models LIKE 'data_type'")->fetch();
            if (!$chkRmData) {
                $conn->exec("ALTER TABLE dtc_running_models ADD COLUMN data_type VARCHAR(50) NOT NULL DEFAULT 'General' AFTER model_name");
            }
        } catch (Throwable $t) {}

        try {
            $chkCpType = $conn->query("SHOW COLUMNS FROM dtc_checkpoints LIKE 'checkpoint_type'")->fetch();
            if (!$chkCpType) {
                $conn->exec("ALTER TABLE dtc_checkpoints ADD COLUMN checkpoint_type VARCHAR(50) DEFAULT 'Qualitative' AFTER checkpoint_name");
            }
        } catch (Throwable $t) {}

        $columnsEnsured = true;
    }

    $prodHour = (int)date('H');
    $prodToday = ($prodHour < 7) ? date('Y-m-d', strtotime('-1 day')) : date('Y-m-d');
    $currentMonth = date('Y-m');
    $period = isset($_GET['period']) ? trim($_GET['period']) : 'all';

    // Define all filters UP FRONT (before $wherePeriod logic, karena EXISTS butuh $model_filter/$selected_month)
    $selected_month = trim($_GET['month'] ?? '');
    $line_filter = trim($_GET['line'] ?? '');
    $model_filter = trim($_GET['model'] ?? '');
    $section_filter = trim($_GET['section'] ?? '');
    $type_filter = trim($_GET['type'] ?? '');
    $item_check_filter = trim($_GET['item_check'] ?? '');

    // Endpoint to fetch distinct past months for dropdown filter
    // Endpoint to fetch distinct past months for dropdown filter
    if (isset($_GET['action']) && $_GET['action'] === 'get_months') {
        $stmtMonths = $conn->prepare("
            SELECT DISTINCT p.target_month,
                   CASE 
                       WHEN p.target_month = :current_month THEN CONCAT(DATE_FORMAT(STR_TO_DATE(CONCAT(p.target_month, '-01'), '%Y-%m-%d'), '%b %Y'), ' (s/d H-1)')
                       ELSE DATE_FORMAT(STR_TO_DATE(CONCAT(p.target_month, '-01'), '%Y-%m-%d'), '%b %Y')
                   END as label
            FROM dtc_master_parameters p
            LEFT JOIN dtc_master_dtc_specs spec ON p.spec_id = spec.spec_id
            WHERE p.target_month IS NOT NULL AND p.target_month <= :current_month
            " . getIPAccessFilterSQL('COALESCE(p.line_name, spec.line_name)', 'COALESCE(p.section_name, spec.section_name)') . "
            " . getUserAccessFilterSQL('COALESCE(p.line_name, spec.line_name)', 'COALESCE(p.section_name, spec.section_name)') . "
            ORDER BY p.target_month DESC
        ");
        $stmtMonths->execute([':current_month' => $currentMonth]);
        $months = $stmtMonths->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(["status" => "success", "months" => $months]);
        exit;
    }

    // Endpoint: opsi filter (Line/Section/ItemCheck) khusus bulan berjalan,
    // hanya yang benar-benar ada datanya + lolos running models + access filter.
    // Ini mencegah user pilih kombinasi yang pasti kosong (mis. REF 01/Accessories padahal data REF 02/Pre Case).
    if (isset($_GET['action']) && $_GET['action'] === 'get_filter_options') {
        $optMonth = trim($_GET['month'] ?? $currentMonth);
        if ($optMonth === '') $optMonth = $currentMonth;
        $existsRM = " AND EXISTS (
            SELECT 1 FROM dtc_running_models rm
            WHERE rm.target_month = :opt_month
              AND rm.is_active = 1
              AND UPPER(TRIM(rm.model_name)) = UPPER(TRIM(COALESCE(p.model_name, spec.model_name)))
              AND UPPER(TRIM(rm.line_name)) = UPPER(TRIM(COALESCE(p.line_name, spec.line_name)))
              AND UPPER(TRIM(rm.section_name)) = UPPER(TRIM(COALESCE(p.section_name, spec.section_name)))
        ) ";
        $accSQL = getIPAccessFilterSQL('COALESCE(p.line_name, spec.line_name)', 'COALESCE(p.section_name, spec.section_name)')
                . getUserAccessFilterSQL('COALESCE(p.line_name, spec.line_name)', 'COALESCE(p.section_name, spec.section_name)');
        $stmtL = $conn->prepare("
            SELECT DISTINCT COALESCE(p.line_name, spec.line_name) AS line_name
            FROM dtc_master_parameters p LEFT JOIN dtc_master_dtc_specs spec ON p.spec_id = spec.spec_id
            WHERE p.target_month = :opt_month AND COALESCE(p.line_name, spec.line_name) IS NOT NULL
              AND TRIM(COALESCE(p.line_name, spec.line_name)) != '' $existsRM $accSQL ORDER BY 1");
        $stmtL->execute([':opt_month' => $optMonth]);
        $optLines = $stmtL->fetchAll(PDO::FETCH_COLUMN);
        $stmtS = $conn->prepare("
            SELECT DISTINCT COALESCE(p.line_name, spec.line_name) AS line_name,
                            COALESCE(p.section_name, spec.section_name) AS section_name
            FROM dtc_master_parameters p LEFT JOIN dtc_master_dtc_specs spec ON p.spec_id = spec.spec_id
            WHERE p.target_month = :opt_month AND COALESCE(p.section_name, spec.section_name) IS NOT NULL
              AND TRIM(COALESCE(p.section_name, spec.section_name)) != '' $existsRM $accSQL ORDER BY 1, 2");
        $stmtS->execute([':opt_month' => $optMonth]);
        $optSections = $stmtS->fetchAll(PDO::FETCH_ASSOC);
        $stmtI = $conn->prepare("
            SELECT DISTINCT COALESCE(p.line_name, spec.line_name) AS line_name,
                            COALESCE(p.section_name, spec.section_name) AS section_name,
                            COALESCE(p.item_check_name, spec.item_check_name) AS item_check_name
            FROM dtc_master_parameters p LEFT JOIN dtc_master_dtc_specs spec ON p.spec_id = spec.spec_id
            WHERE p.target_month = :opt_month AND COALESCE(p.item_check_name, spec.item_check_name) IS NOT NULL
              AND TRIM(COALESCE(p.item_check_name, spec.item_check_name)) != '' $existsRM $accSQL ORDER BY 1, 2, 3");
        $stmtI->execute([':opt_month' => $optMonth]);
        $optItems = $stmtI->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode(["status" => "success", "month" => $optMonth, "lines" => $optLines, "sections" => $optSections, "items" => $optItems]);
        exit;
    }

    $wherePeriod = "";
    $queryParams = [];

    if ($period === 'current') {
        $wherePeriod = " AND p.target_month = :current_month ";
        $queryParams[':current_month'] = $currentMonth;

        // In current month view, if no specific model is selected, strictly filter to active running models
        if (empty($model_filter) && (empty($selected_month) || $selected_month === $currentMonth)) {
            $wherePeriod .= " AND EXISTS (
                SELECT 1 FROM dtc_running_models rm 
                WHERE rm.target_month = :current_month 
                  AND rm.is_active = 1 
                  AND UPPER(TRIM(rm.model_name)) = UPPER(TRIM(COALESCE(p.model_name, spec.model_name)))
                  AND UPPER(TRIM(rm.line_name)) = UPPER(TRIM(COALESCE(p.line_name, spec.line_name)))
                  AND UPPER(TRIM(rm.section_name)) = UPPER(TRIM(COALESCE(p.section_name, spec.section_name)))
            ) ";
        }
    } else if ($period === 'history') {
        $wherePeriod = " AND (p.target_month <= :current_month OR p.target_month IS NULL) ";
        $queryParams[':current_month'] = $currentMonth;
    }

    if (!empty($selected_month)) {
        $wherePeriod .= " AND p.target_month = :sel_month ";
        $queryParams[':sel_month'] = $selected_month;
    }

    if (!empty($line_filter)) {
        $wherePeriod .= " AND (p.line_name = :line OR spec.line_name = :line) ";
        $queryParams[':line'] = $line_filter;
    }

    if (!empty($model_filter)) {
        $wherePeriod .= " AND (p.model_name = :model OR spec.model_name = :model) ";
        $queryParams[':model'] = $model_filter;
    }

    if (!empty($section_filter)) {
        $wherePeriod .= " AND (p.section_name = :sec OR spec.section_name = :sec) ";
        $queryParams[':sec'] = $section_filter;
    }

    if (!empty($type_filter)) {
        $wherePeriod .= " AND (p.data_type = :type OR spec.data_type = :type) ";
        $queryParams[':type'] = $type_filter;
    }

    if (!empty($item_check_filter)) {
        $wherePeriod .= " AND (p.item_check_name = :ic OR spec.item_check_name = :ic) ";
        $queryParams[':ic'] = $item_check_filter;
    }

    $oos_only = trim($_GET['oos_only'] ?? '0');
    if ($oos_only === '1') {
        $dateCondOOSFilter = ($period === 'history')
            ? " AND DATE_FORMAT(s.inspection_date, '%Y-%m') = p.target_month AND (p.target_month < '$currentMonth' OR s.inspection_date < '$prodToday') "
            : " AND DATE_FORMAT(s.inspection_date, '%Y-%m') = p.target_month ";
        $wherePeriod .= " AND EXISTS (
            SELECT 1 
            FROM dtc_measurements m 
            JOIN dtc_inspection_sessions s ON m.session_id = s.session_id 
            JOIN dtc_master_parameters p2 ON s.parameter_id = p2.parameter_id
            LEFT JOIN dtc_master_dtc_specs spec2 ON p2.spec_id = spec2.spec_id
            LEFT JOIN dtc_checkpoints c ON m.checkpoint_id = c.checkpoint_id
            WHERE s.parameter_id = p.parameter_id 
              AND s.is_active = 1 
              {$dateCondOOSFilter}
              AND (
                  CASE 
                      WHEN c.lsl IS NOT NULL OR c.usl IS NOT NULL THEN (
                          m.sample_value IS NOT NULL AND TRIM(m.sample_value) != '' AND m.sample_value REGEXP '^[0-9.-]+$'
                          AND (
                              (c.lsl IS NOT NULL AND CAST(m.sample_value AS DECIMAL(10,4)) < c.lsl)
                              OR
                              (c.usl IS NOT NULL AND CAST(m.sample_value AS DECIMAL(10,4)) > c.usl)
                          )
                      )
                      WHEN (UPPER(TRIM(COALESCE(p2.data_type, spec2.data_type))) IN ('TIME CHECK', 'F/PROOF')
                            OR LOWER(TRIM(COALESCE(p2.measuring_item, spec2.measuring_item))) = 'qualitative') THEN (
                          UPPER(TRIM(m.sample_value)) = 'NG'
                      )
                      ELSE (
                          (UPPER(TRIM(m.sample_value)) = 'NG')
                          OR (
                              m.sample_value IS NOT NULL AND TRIM(m.sample_value) != '' AND m.sample_value REGEXP '^[0-9.-]+$'
                              AND (
                                  (COALESCE(p2.lsl, spec2.lsl) IS NOT NULL AND CAST(m.sample_value AS DECIMAL(10,4)) < COALESCE(p2.lsl, spec2.lsl))
                                  OR
                                  (COALESCE(p2.usl, spec2.usl) IS NOT NULL AND CAST(m.sample_value AS DECIMAL(10,4)) > COALESCE(p2.usl, spec2.usl))
                              )
                          )
                      )
                  END
              )
        ) ";
    }

    $search_value = '';
    if (isset($_GET['search']['value']) && trim($_GET['search']['value']) !== '') {
        $search_value = trim($_GET['search']['value']);
    } else if (isset($_GET['search_val']) && trim($_GET['search_val']) !== '') {
        $search_value = trim($_GET['search_val']);
    }

    $whereSearch = "";
    if (!empty($search_value)) {
        $whereSearch = " AND (p.model_name LIKE :kw OR p.item_check_name LIKE :kw OR p.process_name LIKE :kw OR spec.model_name LIKE :kw OR spec.item_check_name LIKE :kw) ";
        $queryParams[':kw'] = '%' . $search_value . '%';
    }

    $is_server_side = isset($_GET['draw']) || isset($_GET['start']);

    // Count Total Records
    $sqlTotal = "SELECT COUNT(*) FROM dtc_master_parameters p LEFT JOIN dtc_master_dtc_specs spec ON p.spec_id = spec.spec_id WHERE 1=1 " . $wherePeriod . getIPAccessFilterSQL('COALESCE(p.line_name, spec.line_name)', 'COALESCE(p.section_name, spec.section_name)') . getUserAccessFilterSQL('COALESCE(p.line_name, spec.line_name)', 'COALESCE(p.section_name, spec.section_name)');
    $stmtTotal = $conn->prepare($sqlTotal);
    $paramsNoKw = $queryParams;
    unset($paramsNoKw[':kw']);
    $stmtTotal->execute($paramsNoKw);
    $recordsTotal = (int)$stmtTotal->fetchColumn();

    // Count Filtered Records
    $sqlFiltered = "SELECT COUNT(*) FROM dtc_master_parameters p LEFT JOIN dtc_master_dtc_specs spec ON p.spec_id = spec.spec_id WHERE 1=1 " . $wherePeriod . $whereSearch . getIPAccessFilterSQL('COALESCE(p.line_name, spec.line_name)', 'COALESCE(p.section_name, spec.section_name)') . getUserAccessFilterSQL('COALESCE(p.line_name, spec.line_name)', 'COALESCE(p.section_name, spec.section_name)');
    $stmtFiltered = $conn->prepare($sqlFiltered);
    $stmtFiltered->execute($queryParams);
    $recordsFiltered = (int)$stmtFiltered->fetchColumn();

    // Paging Limit & Offset
    $start = isset($_GET['start']) ? intval($_GET['start']) : 0;
    $length = isset($_GET['length']) ? intval($_GET['length']) : 10;
    if ($length <= 0) $length = 10;

    $limitClause = "";
    if ($is_server_side) {
        $limitClause = " LIMIT " . $start . ", " . $length;
    }

    $orderColIdx = isset($_GET['order'][0]['column']) ? (int)$_GET['order'][0]['column'] : 1;
    $orderDir = (isset($_GET['order'][0]['dir']) && strtolower(trim($_GET['order'][0]['dir'])) === 'asc') ? 'ASC' : 'DESC';

    $dateCondOOSOrder = ($period === 'history')
        ? " AND DATE_FORMAT(s_o.inspection_date, '%Y-%m') = p.target_month AND (p.target_month < '$currentMonth' OR s_o.inspection_date < '$prodToday') "
        : " AND DATE_FORMAT(s_o.inspection_date, '%Y-%m') = p.target_month ";

    $oosOrderExpr = "(SELECT COUNT(*)
        FROM dtc_measurements m_o
        JOIN dtc_inspection_sessions s_o ON m_o.session_id = s_o.session_id
        LEFT JOIN dtc_checkpoints c_o ON m_o.checkpoint_id = c_o.checkpoint_id
        WHERE s_o.parameter_id = p.parameter_id
          AND s_o.is_active = 1
          {$dateCondOOSOrder}
          AND (
              CASE
                  WHEN c_o.lsl IS NOT NULL OR c_o.usl IS NOT NULL THEN (
                      m_o.sample_value IS NOT NULL AND TRIM(m_o.sample_value) != '' AND m_o.sample_value REGEXP '^[0-9.-]+$'
                      AND (
                          (c_o.lsl IS NOT NULL AND CAST(m_o.sample_value AS DECIMAL(10,4)) < c_o.lsl)
                          OR (c_o.usl IS NOT NULL AND CAST(m_o.sample_value AS DECIMAL(10,4)) > c_o.usl)
                      )
                  )
                  WHEN (UPPER(TRIM(COALESCE(p.data_type, spec.data_type))) IN ('TIME CHECK', 'F/PROOF')
                        OR LOWER(TRIM(COALESCE(p.measuring_item, spec.measuring_item))) = 'qualitative') THEN (
                      UPPER(TRIM(m_o.sample_value)) = 'NG'
                  )
                  ELSE (
                      (UPPER(TRIM(m_o.sample_value)) = 'NG')
                      OR (
                          m_o.sample_value IS NOT NULL AND TRIM(m_o.sample_value) != '' AND m_o.sample_value REGEXP '^[0-9.-]+$'
                          AND (
                              (COALESCE(p.lsl, spec.lsl) IS NOT NULL AND CAST(m_o.sample_value AS DECIMAL(10,4)) < COALESCE(p.lsl, spec.lsl))
                              OR (COALESCE(p.usl, spec.usl) IS NOT NULL AND CAST(m_o.sample_value AS DECIMAL(10,4)) > COALESCE(p.usl, spec.usl))
                          )
                      )
                  )
              END
          )
    )";

    switch ($orderColIdx) {
        case 1:
            $orderBySql = "p.target_month $orderDir, p.parameter_id DESC";
            break;
        case 2:
            $orderBySql = "COALESCE(p.line_name, spec.line_name) $orderDir, COALESCE(p.section_name, spec.section_name) $orderDir, p.parameter_id DESC";
            break;
        case 3:
            $orderBySql = "COALESCE(p.model_name, spec.model_name) $orderDir, p.parameter_id DESC";
            break;
        case 4:
            $orderBySql = "COALESCE(p.item_check_name, spec.item_check_name) $orderDir, COALESCE(p.sub_item_check_name, spec.sub_item_check_name) $orderDir, COALESCE(p.process_name, spec.process_name) $orderDir, p.parameter_id DESC";
            break;
        case 5:
            $orderBySql = "$oosOrderExpr $orderDir, p.parameter_id DESC";
            break;
        case 6:
            $orderBySql = "operator_name $orderDir, p.parameter_id DESC";
            break;
        default:
            $orderBySql = "p.target_month DESC, p.parameter_id DESC";
            break;
    }

    $sql = "SELECT 
                DATE_FORMAT(STR_TO_DATE(CONCAT(p.target_month, '-01'), '%Y-%m-%d'), '%b %Y') as inspection_month,
                p.target_month as raw_month,
                p.parameter_id,
                COALESCE(p.line_name, spec.line_name) as line_name,
                COALESCE(p.section_name, spec.section_name) as section_name,
                COALESCE(p.process_name, spec.process_name) as process_name,
                COALESCE(p.model_name, spec.model_name) as model_name,
                COALESCE(p.item_check_name, spec.item_check_name) as item_check_name,
                COALESCE(p.sub_item_check_name, spec.sub_item_check_name) as sub_item_check_name,
                COALESCE(p.data_type, spec.data_type) as data_type,
                COALESCE(p.measuring_item, spec.measuring_item) as measuring_item,
                COALESCE(p.lsl, spec.lsl) as lsl,
                COALESCE(p.usl, spec.usl) as usl,
                COALESCE(p.target_value, spec.target_value) as target_value,
                (SELECT AVG(m.sample_value) FROM dtc_measurements m JOIN dtc_inspection_sessions s ON m.session_id = s.session_id WHERE s.parameter_id = p.parameter_id AND s.is_active = 1 AND m.sample_value IS NOT NULL AND m.sample_value REGEXP '^[0-9.]+$') as pop_mean,
                (SELECT STDDEV_SAMP(m.sample_value) FROM dtc_measurements m JOIN dtc_inspection_sessions s ON m.session_id = s.session_id WHERE s.parameter_id = p.parameter_id AND s.is_active = 1 AND m.sample_value IS NOT NULL AND m.sample_value REGEXP '^[0-9.]+$') as pop_std,
                COALESCE((
                    SELECT MAX(u.full_name) 
                    FROM dtc_inspection_sessions s 
                    JOIN dtc_users u ON s.operator_id = u.user_id 
                    WHERE s.parameter_id = p.parameter_id AND s.is_active = 1
                ), 'System Admin') as operator_name
            FROM dtc_master_parameters p
            LEFT JOIN dtc_master_dtc_specs spec ON p.spec_id = spec.spec_id
            WHERE 1=1 " . $wherePeriod . $whereSearch . getIPAccessFilterSQL('COALESCE(p.line_name, spec.line_name)', 'COALESCE(p.section_name, spec.section_name)') . "
                " . getUserAccessFilterSQL('COALESCE(p.line_name, spec.line_name)', 'COALESCE(p.section_name, spec.section_name)') . "
            ORDER BY " . $orderBySql . " " . $limitClause;
            
    $stmt = $conn->prepare($sql);
    $stmt->execute($queryParams);
    
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Load time matrix labels for overdue calculation
    $stmtLbl = $conn->prepare("SELECT setting_key, setting_value FROM dtc_app_settings WHERE setting_key LIKE 'time_matrix_labels_%'");
    $stmtLbl->execute();
    $tLineLabels = [];
    while ($rowLbl = $stmtLbl->fetch(PDO::FETCH_ASSOC)) {
        $val = is_resource($rowLbl['setting_value']) ? stream_get_contents($rowLbl['setting_value']) : $rowLbl['setting_value'];
        $decoded = normalizeTimeLabels(json_decode($val, true));
        if ($decoded) {
            $ln = str_replace('time_matrix_labels_', '', $rowLbl['setting_key']);
            $tLineLabels[$ln] = $decoded;
        }
    }
    $defaultSlots = ['07:30','09:40','12:40','14:40','16:40','18:40','20:05','22:30','00:30','02:30'];
    $nowH = (int)date('H');
    $nowM = (int)date('i');

    // Load today's filled sample sequences per parameter
    $stmtFilled = $conn->prepare("
        SELECT s.parameter_id, m.sample_label
        FROM dtc_inspection_sessions s
        JOIN dtc_measurements m ON s.session_id = m.session_id
        WHERE s.inspection_date = :today AND m.sample_value IS NOT NULL AND m.sample_value != ''
    ");
    $stmtFilled->execute([':today' => $prodToday]);
    $filledMap = [];
    while ($rf = $stmtFilled->fetch(PDO::FETCH_ASSOC)) {
        $filledMap[$rf['parameter_id']][$rf['sample_label']] = true;
    }

    // Load set of parameter IDs that have at least one checkpoint defined
    $stmtHasCp = $conn->query("SELECT DISTINCT parameter_id FROM dtc_checkpoints");
    $paramsWithCheckpoints = array_flip($stmtHasCp->fetchAll(PDO::FETCH_COLUMN));

    if (!function_exists('isSlotPast')) {
        function isSlotPast($timeStr, $nowH, $nowM) {
            if (!$timeStr) return false;
            $tp = explode(':', trim($timeStr));
            if (count($tp) < 2) return false;
            $h = (int)$tp[0];
            $m = (int)$tp[1];
            if ($h >= 24) $h = $h - 24;

            // Production day runs from 07:00 AM to 07:00 AM next morning.
            // Hours < 7 (e.g. 00:30, 02:30, 04:30) belong to night shift (next calendar day morning, +24h).
            $slotMinutesFrom7 = ($h < 7 ? $h + 24 : $h) * 60 + $m;
            $nowMinutesFrom7 = ($nowH < 7 ? $nowH + 24 : $nowH) * 60 + $nowM;

            return $slotMinutesFrom7 <= $nowMinutesFrom7;
        }
    }

    // Load active running models for today's month to get their created_at timestamps
    $activeRMMap = [];
    try {
        $stmtRMList = $conn->prepare("
            SELECT UPPER(TRIM(model_name)) as mname, UPPER(TRIM(line_name)) as lname, UPPER(TRIM(section_name)) as sname, created_at 
            FROM dtc_running_models 
            WHERE is_active = 1 AND target_month = :month
        ");
        $stmtRMList->execute([':month' => $currentMonth]);
        while ($rRM = $stmtRMList->fetch(PDO::FETCH_ASSOC)) {
            $key = $rRM['mname'] . '|' . $rRM['lname'] . '|' . $rRM['sname'];
            $activeRMMap[$key] = $rRM['created_at'];
            if (!isset($activeRMMap[$rRM['mname']])) {
                $activeRMMap[$rRM['mname']] = $rRM['created_at'];
            }
        }
    } catch (Throwable $tRM) {
        try {
            $stmtRMList = $conn->prepare("
                SELECT UPPER(TRIM(model_name)) as mname, UPPER(TRIM(line_name)) as lname, UPPER(TRIM(section_name)) as sname 
                FROM dtc_running_models 
                WHERE is_active = 1 AND target_month = :month
            ");
            $stmtRMList->execute([':month' => $currentMonth]);
            while ($rRM = $stmtRMList->fetch(PDO::FETCH_ASSOC)) {
                $key = $rRM['mname'] . '|' . $rRM['lname'] . '|' . $rRM['sname'];
                $activeRMMap[$key] = null;
                if (!isset($activeRMMap[$rRM['mname']])) {
                    $activeRMMap[$rRM['mname']] = null;
                }
            }
        } catch (Throwable $tRM2) {}
    }

    // Batch query Out of Spec (OOS) counts for loaded parameters
    $paramIds = array_column($results, 'parameter_id');
    $oosMap = [];
    if (!empty($paramIds)) {
        try {
            $inClause = implode(',', array_map('intval', $paramIds));
            $dateCondOOSCount = ($period === 'history')
                ? " AND DATE_FORMAT(s.inspection_date, '%Y-%m') = p.target_month AND (p.target_month < '$currentMonth' OR s.inspection_date < '$prodToday') "
                : " AND DATE_FORMAT(s.inspection_date, '%Y-%m') = p.target_month ";
            $sqlOOS = "
                SELECT s.parameter_id, COUNT(*) as total_oos
                FROM dtc_measurements m
                JOIN dtc_inspection_sessions s ON m.session_id = s.session_id
                JOIN dtc_master_parameters p ON s.parameter_id = p.parameter_id
                LEFT JOIN dtc_master_dtc_specs spec ON p.spec_id = spec.spec_id
                LEFT JOIN dtc_checkpoints c ON m.checkpoint_id = c.checkpoint_id
                WHERE s.parameter_id IN ($inClause)
                  AND s.is_active = 1
                  {$dateCondOOSCount}
                  AND (
                      CASE 
                          WHEN c.lsl IS NOT NULL OR c.usl IS NOT NULL THEN (
                              m.sample_value IS NOT NULL AND TRIM(m.sample_value) != '' AND m.sample_value REGEXP '^[0-9.-]+$'
                              AND (
                                  (c.lsl IS NOT NULL AND CAST(m.sample_value AS DECIMAL(10,4)) < c.lsl)
                                  OR
                                  (c.usl IS NOT NULL AND CAST(m.sample_value AS DECIMAL(10,4)) > c.usl)
                              )
                          )
                          WHEN (UPPER(TRIM(COALESCE(p.data_type, spec.data_type))) IN ('TIME CHECK', 'F/PROOF')
                                OR LOWER(TRIM(COALESCE(p.measuring_item, spec.measuring_item))) = 'qualitative') THEN (
                              UPPER(TRIM(m.sample_value)) = 'NG'
                          )
                          ELSE (
                              (UPPER(TRIM(m.sample_value)) = 'NG')
                              OR (
                                  m.sample_value IS NOT NULL AND TRIM(m.sample_value) != '' AND m.sample_value REGEXP '^[0-9.-]+$'
                                  AND (
                                      (COALESCE(p.lsl, spec.lsl) IS NOT NULL AND CAST(m.sample_value AS DECIMAL(10,4)) < COALESCE(p.lsl, spec.lsl))
                                      OR
                                      (COALESCE(p.usl, spec.usl) IS NOT NULL AND CAST(m.sample_value AS DECIMAL(10,4)) > COALESCE(p.usl, spec.usl))
                                  )
                              )
                          )
                      END
                  )
                GROUP BY s.parameter_id
            ";
            $stmtOOS = $conn->query($sqlOOS);
            if ($stmtOOS) {
                while ($rOOS = $stmtOOS->fetch(PDO::FETCH_ASSOC)) {
                    $oosMap[$rOOS['parameter_id']] = (int)$rOOS['total_oos'];
                }
            }
        } catch (Throwable $tOOS) {
            error_log("OOS query in c_dtc_list.php failed: " . $tOOS->getMessage());
        }
    }

    foreach ($results as &$row) {
        $row['oos_count'] = $oosMap[$row['parameter_id']] ?? 0;
        $row['prod_today'] = $prodToday;
        $row['period'] = $period;
        $row['monthly_zst'] = null;
        $row['monthly_zlt'] = null;
        if (isset($row['pop_std']) && $row['pop_std'] > 0 && isset($row['pop_mean']) && $row['lsl'] !== null && $row['usl'] !== null) {
            $mean = (float)$row['pop_mean'];
            $std = (float)$row['pop_std'];
            $lsl = (float)$row['lsl'];
            $usl = (float)$row['usl'];
            
            $cp = ($usl - $lsl) / (6 * $std);
            $cpu = ($usl - $mean) / (3 * $std);
            $cpl = ($mean - $lsl) / (3 * $std);
            $cpk = min($cpu, $cpl);
            
            $zst = 3 * $cp;
            $zlt = 3 * $cpk;
            
            $row['monthly_zst'] = round($zst, 2);
            $row['monthly_zlt'] = round($zlt, 2);
        }

        // Calculate overdue_today_count: past-time slots not yet filled for today
        // Rule: Quantitative (CTQ/CTP) — checkpoints auto-generated, ALWAYS count overdue
        //       Qualitative (Time Check/F/Proof) — checkpoints must be added manually first,
        //       only count overdue if at least one checkpoint has been defined
        $pid = $row['parameter_id'];
        $measuringItem = strtolower(trim($row['measuring_item'] ?? 'quantitative'));
        $isQualitative = ($measuringItem === 'qualitative');

        $mNameKey = strtoupper(trim($row['model_name'] ?? ''));
        $lNameKey = strtoupper(trim($row['line_name'] ?? ''));
        $sNameKey = strtoupper(trim($row['section_name'] ?? ''));
        $comboKey = $mNameKey . '|' . $lNameKey . '|' . $sNameKey;

        $rmCreatedAt = $activeRMMap[$comboKey] ?? ($activeRMMap[$mNameKey] ?? null);
        $row['rm_created_at'] = $rmCreatedAt;

        if ($isQualitative && !isset($paramsWithCheckpoints[$pid])) {
            // Qualitative param with no checkpoints yet — not overdue (nothing to fill yet)
            $row['overdue_today_count'] = 0;
        } else {
            $lineName = $row['line_name'] ?? '';
            $slots = isset($tLineLabels[$lineName]) ? $tLineLabels[$lineName] : $defaultSlots;
            $overdueCount = 0;

            $createdMinsFrom7 = null;
            if ($rmCreatedAt) {
                $createdParts = explode(' ', trim($rmCreatedAt));
                $cDate = $createdParts[0] ?? '';
                $cTime = $createdParts[1] ?? '';
                if ($cDate === $prodToday && !empty($cTime)) {
                    $tp = explode(':', $cTime);
                    $cH = (int)($tp[0] ?? 0);
                    $cM = (int)($tp[1] ?? 0);
                    if ($cH >= 7) {
                        $createdMinsFrom7 = ($cH - 7) * 60 + $cM;
                    }
                }
            }

            foreach ($slots as $idx => $timeStr) {
                if (isset($filledMap[$pid][$timeStr])) continue;

                $stp = explode(':', trim($timeStr));
                $sh = (int)($stp[0] ?? 0);
                $sm = (int)($stp[1] ?? 0);
                if ($sh >= 24) $sh -= 24;
                $shShift = $sh < 7 ? $sh + 24 : $sh;
                $curSlotMinsFrom7 = ($shShift - 7) * 60 + $sm;

                $nextTimeStr = $slots[$idx + 1] ?? null;
                if ($nextTimeStr) {
                    $ntp = explode(':', trim($nextTimeStr));
                    $nsh = (int)($ntp[0] ?? 0);
                    $nsm = (int)($ntp[1] ?? 0);
                    if ($nsh >= 24) $nsh -= 24;
                    $nshShift = $nsh < 7 ? $nsh + 24 : $nsh;
                    $nextSlotMinsFrom7 = ($nshShift - 7) * 60 + $nsm;
                } else {
                    $nextSlotMinsFrom7 = $curSlotMinsFrom7 + 120;
                }

                // If running model was created AFTER this slot time -> NOT OVERDUE!
                if ($createdMinsFrom7 !== null && $createdMinsFrom7 > $curSlotMinsFrom7) {
                    continue;
                }

                if (isSlotPast($timeStr, $nowH, $nowM)) {
                    $overdueCount++;
                }
            }
            $row['overdue_today_count'] = $overdueCount;
        }
    }
    
    if ($is_server_side) {
        echo json_encode([
            "draw" => isset($_GET['draw']) ? intval($_GET['draw']) : 1,
            "recordsTotal" => $recordsTotal,
            "recordsFiltered" => $recordsFiltered,
            "data" => $results
        ]);
    } else {
        echo json_encode(["data" => $results]);
    }
    
} catch (Throwable $e) {
    error_log("c_dtc_list.php error: " . $e->getMessage());
    if (isset($is_server_side) && $is_server_side) {
        echo json_encode([
            "draw" => isset($_GET['draw']) ? intval($_GET['draw']) : 1,
            "recordsTotal" => 0,
            "recordsFiltered" => 0,
            "data" => [],
            "error" => $e->getMessage()
        ], JSON_INVALID_UTF8_SUBSTITUTE);
    } else {
        echo json_encode(["data" => [], "error" => $e->getMessage()], JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
?>
