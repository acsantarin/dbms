<?php
// ============================================================
// BARANGAY MANAGEMENT SYSTEM
// SHARED HELPERS
// Used by: Certificates, Documents, Non-Residents, Reports, Dashboard
// ============================================================
//
// Every function name starts with bms_ so it cannot clash with the
// helper functions that already exist inside the other pages.
// Include this file AFTER includes/auth.php.
// ============================================================

if (!function_exists('bms_h')) {

    /** Escape text for safe output inside HTML. */
    function bms_h($value): string
    {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
    }

    /** Read a trimmed text value from $_POST (empty string if missing). */
    function bms_post(string $key): string
    {
        $value = $_POST[$key] ?? '';
        return is_string($value) ? trim($value) : '';
    }

    /** True when the submitted form carries the same CSRF token as the session. */
    function bms_csrf_ok(): bool
    {
        $submitted = $_POST['csrf_token'] ?? '';
        $session = (string) ($_SESSION['csrf_token'] ?? '');
        return is_string($submitted) && $session !== '' && hash_equals($session, $submitted);
    }

    /** Remember a one-time message to show after the page reloads. */
    function bms_flash_set(string $scope, string $type, string $message): void
    {
        $_SESSION['bms_flash'][$scope] = ['type' => $type === 'error' ? 'error' : 'success', 'message' => $message];
    }

    /** Get (and clear) the one-time message for a page. */
    function bms_flash_get(string $scope): array
    {
        $flash = $_SESSION['bms_flash'][$scope] ?? [];
        unset($_SESSION['bms_flash'][$scope]);
        return is_array($flash) ? $flash : [];
    }

    /** "First Middle Last Suffix" from a database row. */
    function bms_full_name(array $row, string $prefix = ''): string
    {
        $parts = [
            $row[$prefix . 'first_name'] ?? '',
            $row[$prefix . 'middle_name'] ?? '',
            $row[$prefix . 'last_name'] ?? '',
            $row[$prefix . 'suffix'] ?? '',
        ];
        $parts = array_filter($parts, static fn($part) => $part !== null && trim((string) $part) !== '');
        return implode(' ', array_map('trim', $parts));
    }

    /** Today's date in the Philippines (does not depend on the PHP timezone setting). */
    function bms_today(): DateTimeImmutable
    {
        return new DateTimeImmutable('today', new DateTimeZone('Asia/Manila'));
    }

    /** Strict YYYY-MM-DD parser. Returns null for anything else (including 2026-02-31). */
    function bms_parse_date(string $value): ?DateTimeImmutable
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('Asia/Manila'));
        if (!$date || $date->format('Y-m-d') !== $value) {
            return null;
        }
        return $date;
    }

    /** Age in whole years (0 if the birth date is in the future, null if unknown). */
    function bms_age(?string $birthDate, ?DateTimeImmutable $on = null): ?int
    {
        if ($birthDate === null || $birthDate === '') {
            return null;
        }
        $birth = bms_parse_date(substr($birthDate, 0, 10));
        if (!$birth) {
            return null;
        }
        $on = $on ?? bms_today();
        return $birth > $on ? 0 : $birth->diff($on)->y;
    }

    /** Nicely formatted date, or an em dash when empty. */
    function bms_date_label(?string $value, string $format = 'M d, Y'): string
    {
        if ($value === null || $value === '' || strncmp($value, '0000', 4) === 0) {
            return '—';
        }
        $time = strtotime($value);
        return $time === false ? '—' : date($format, $time);
    }

    /** Barangay name, city, province (edit includes/barangay_info.php to change). */
    function bms_info(): array
    {
        static $info = null;
        if ($info === null) {
            $info = require __DIR__ . '/barangay_info.php';
        }
        return $info;
    }

    /** JSON that is safe to place inside an HTML attribute. */
    function bms_json_attr($data): string
    {
        return htmlspecialchars(
            (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
            ENT_QUOTES,
            'UTF-8'
        );
    }

    /** JSON that is safe to place inside a <script type="application/json"> block. */
    function bms_json_script($data): string
    {
        return (string) json_encode(
            $data,
            JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_PARTIAL_OUTPUT_ON_ERROR
        );
    }

    /**
     * Replace the temporary code of a freshly inserted row with a readable one
     * (for example CERT-0007). Call it inside the same transaction as the INSERT.
     * If that code is already taken it moves on to the next number.
     */
    function bms_assign_code(mysqli $conn, string $table, string $idColumn, string $codeColumn, int $id, string $prefix): string
    {
        if (!preg_match('/^[a-z_]+$/', $table) || !preg_match('/^[a-z_]+$/', $idColumn) || !preg_match('/^[a-z_]+$/', $codeColumn)) {
            throw new InvalidArgumentException('Invalid table or column name.');
        }

        $number = $id;
        for ($attempt = 0; $attempt < 1000; $attempt++, $number++) {
            $code = $prefix . str_pad((string) $number, 4, '0', STR_PAD_LEFT);
            $stmt = $conn->prepare("UPDATE `$table` SET `$codeColumn` = ? WHERE `$idColumn` = ?");
            $stmt->bind_param('si', $code, $id);
            try {
                $stmt->execute();
                $stmt->close();
                return $code;
            } catch (mysqli_sql_exception $e) {
                $stmt->close();
                if ((int) $e->getCode() === 1062) {
                    continue; // code already used - try the next number
                }
                throw $e;
            }
        }

        throw new RuntimeException('Could not generate an available code.');
    }

    /** A temporary unique placeholder used between INSERT and bms_assign_code(). */
    function bms_temp_code(): string
    {
        return 'TMP-' . bin2hex(random_bytes(8)); // 20 characters
    }

    /** Certificate types offered by the Certificates page. */
    function bms_certificate_types(): array
    {
        return [
            'Barangay Clearance',
            'Certificate of Residency',
            'Certificate of Indigency',
            'Certificate of Good Moral Character',
        ];
    }

    /**
     * The database has five certificate statuses, the page shows three groups:
     * Released = "Issued", Rejected = "Rejected", everything else = "Pending".
     */
    function bms_certificate_bucket(string $status): string
    {
        if ($status === 'Released') {
            return 'Issued';
        }
        if ($status === 'Rejected') {
            return 'Rejected';
        }
        return 'Pending';
    }

    /** Document types offered by the Documents page, each with its category. */
    function bms_document_types(): array
    {
        return [
            'National ID'              => 'Official Credential',
            'Barangay Clearance'       => 'Certificate',
            'Certificate of Residency' => 'Certificate',
            'Senior Citizen ID'        => 'Official Credential',
            'Birth Certificate'        => 'Personal Document',
        ];
    }

    function bms_document_category(string $type): string
    {
        return bms_document_types()[$type] ?? 'Personal Document';
    }

    /** Active residents for the "choose a resident" search box. */
    function bms_resident_picker_options(mysqli $conn): array
    {
        $options = [];
        $result = $conn->query(
            "SELECT resident_id, resident_code, first_name, middle_name, last_name, suffix, purok, email
             FROM residents
             WHERE resident_status = 'Active'
             ORDER BY last_name ASC, first_name ASC"
        );
        while ($row = $result->fetch_assoc()) {
            $options[] = [
                'id'    => (int) $row['resident_id'],
                'name'  => bms_full_name($row),
                'code'  => (string) $row['resident_code'],
                'purok' => (string) $row['purok'],
                'email' => (string) ($row['email'] ?? ''),
            ];
        }
        $result->free();
        return $options;
    }

    /** Peso amount, for example ₱50.00 */
    function bms_money($amount): string
    {
        return '₱' . number_format((float) $amount, 2);
    }

    /**
     * Turn what was typed into an amount for a DECIMAL(10,2) column.
     * "" gives "0.00", "50" gives "50.00", "1,000.5" gives "1000.50".
     * Returns null when the text is not a valid amount.
     */
    function bms_parse_money(string $raw): ?string
    {
        $raw = str_replace([',', ' ', '₱'], '', trim($raw));
        if ($raw === '') {
            return '0.00';
        }
        if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/', $raw)) {
            return null;
        }
        return number_format((float) $raw, 2, '.', '');
    }

    /** Length in characters (not bytes). */
    function bms_strlen(string $value): int
    {
        return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
    }

    /** Lower-case text (used for the search boxes). */
    function bms_lower(string $value): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    }

    /** Upper-case text (used for names on printed certificates). */
    function bms_upper(string $value): string
    {
        return function_exists('mb_strtoupper') ? mb_strtoupper($value, 'UTF-8') : strtoupper($value);
    }

    /** First letter in capitals (used for the round avatars). */
    function bms_initial(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '?';
        }
        if (function_exists('mb_substr')) {
            return mb_strtoupper(mb_substr($value, 0, 1, 'UTF-8'), 'UTF-8');
        }
        return strtoupper(substr($value, 0, 1));
    }

    /** 1st, 2nd, 3rd, 4th ... */
    function bms_ordinal(int $number): string
    {
        $mod100 = $number % 100;
        if ($mod100 >= 11 && $mod100 <= 13) {
            return $number . 'th';
        }
        switch ($number % 10) {
            case 1:
                return $number . 'st';
            case 2:
                return $number . 'nd';
            case 3:
                return $number . 'rd';
            default:
                return $number . 'th';
        }
    }

    /** File size for people: 850 B, 12.4 KB, 3.2 MB. */
    function bms_format_bytes($bytes): string
    {
        if ($bytes === null || $bytes === '') {
            return '—';
        }
        $bytes = (float) $bytes;
        if ($bytes < 1024) {
            return (int) $bytes . ' B';
        }
        if ($bytes < 1024 * 1024) {
            return number_format($bytes / 1024, 1) . ' KB';
        }
        return number_format($bytes / (1024 * 1024), 1) . ' MB';
    }

    /**
     * Looks at the real content of an uploaded file (not its name) and says what it is.
     * Returns ['ext' => 'pdf'|'jpg'|'png', 'mime' => ...] or null for anything else.
     */
    function bms_detect_upload_type(string $path): ?array
    {
        $handle = @fopen($path, 'rb');
        if (!$handle) {
            return null;
        }
        $head = (string) fread($handle, 8);
        fclose($handle);

        $type = null;
        if (strncmp($head, '%PDF-', 5) === 0) {
            $type = ['ext' => 'pdf', 'mime' => 'application/pdf'];
        } elseif (strncmp($head, "\xFF\xD8\xFF", 3) === 0) {
            $type = ['ext' => 'jpg', 'mime' => 'image/jpeg'];
        } elseif (strncmp($head, "\x89PNG\r\n\x1a\n", 8) === 0) {
            $type = ['ext' => 'png', 'mime' => 'image/png'];
        }
        if ($type === null) {
            return null;
        }

        if ($type['ext'] !== 'pdf') {
            $imageInfo = @getimagesize($path);
            if (!$imageInfo) {
                return null;
            }
            $expected = $type['ext'] === 'jpg' ? IMAGETYPE_JPEG : IMAGETYPE_PNG;
            if ($imageInfo[2] !== $expected) {
                return null;
            }
        }

        if (class_exists('finfo')) {
            $detectedMime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
            if ($detectedMime !== $type['mime']) {
                return null;
            }
        }

        return $type;
    }

    /** A safe name to show on screen and to use for downloads (no folders, no control characters). */
    function bms_clean_file_name(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $cleaned = preg_replace('/[\x00-\x1F\x7F]+/u', '', $name);
        if ($cleaned === null) {
            $cleaned = preg_replace('/[\x00-\x1F\x7F]+/', '', $name);
        }
        $name = trim((string) $cleaned);
        if ($name === '' || $name === '.' || $name === '..') {
            return 'document';
        }
        if (bms_strlen($name) > 200) {
            $extension = pathinfo($name, PATHINFO_EXTENSION);
            $base = pathinfo($name, PATHINFO_FILENAME);
            $keep = 200 - (strlen($extension) + 1);
            $base = function_exists('mb_substr') ? mb_substr($base, 0, $keep, 'UTF-8') : substr($base, 0, $keep);
            $name = $base . ($extension !== '' ? '.' . $extension : '');
        }
        return $name;
    }

    /**
     * Full path of a stored document file on the server, or null when the stored
     * path is not one this system could have written or the file is missing.
     */
    function bms_document_disk_path(string $storedPath): ?string
    {
        if (!preg_match('#^uploads/documents/doc_[a-f0-9]{32}\.(pdf|jpg|png)$#', $storedPath)) {
            return null;
        }
        $full = dirname(__DIR__) . '/' . $storedPath;
        return is_file($full) ? $full : null;
    }

    /** The id of the signed-in user. */
    function bms_user_id(): int
    {
        return (int) ($_SESSION['user_id'] ?? 0);
    }

    /** Street address of a resident row, built from what the Residents page saved. */
    function bms_resident_address(array $row): string
    {
        $houseStreet = trim(trim((string) ($row['house_number'] ?? '')) . ' ' . trim((string) ($row['street'] ?? '')));
        if ($houseStreet === '') {
            $houseStreet = trim((string) ($row['address'] ?? ''));
        }
        $parts = array_filter([$houseStreet, trim((string) ($row['purok'] ?? ''))], static fn($part) => $part !== '');
        return implode(', ', $parts);
    }
}
