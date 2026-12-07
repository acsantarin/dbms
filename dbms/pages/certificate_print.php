<?php

// ============================================================
// BARANGAY MANAGEMENT SYSTEM
// PRINTABLE CERTIFICATE
// ============================================================
//
// Opened by the "Download" button on the Certificates page.
// Only certificates that are already Issued (Released) can be printed.
// Use "Print / Save as PDF" and choose "Save as PDF" to keep a file.
//
// The wording of each certificate is in the "CERTIFICATE WORDING"
// section below, so the barangay can change it in one place.
// ============================================================
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';

header('Cache-Control: private, no-store');


/** A small page used for problems (not found, not issued yet ...). */
function bms_print_problem(int $httpCode, string $message): void
{
    http_response_code($httpCode);
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
        . '<title>Certificate | Barangay Management System</title></head>'
        . '<body style="font-family:Arial,sans-serif;padding:40px;color:#132238">'
        . '<h2 style="margin:0 0 10px">Certificate</h2>'
        . '<p style="margin:0 0 20px">' . bms_h($message) . '</p>'
        . '<a href="certificates.php" style="color:#155eef">&larr; Back to Certificates</a>'
        . '</body></html>';
    exit;
}


$idText = $_GET['id'] ?? '';

if (!is_string($idText) || !ctype_digit($idText) || (int) $idText < 1) {
    bms_print_problem(400, 'The certificate link is not valid.');
}

$certificateId = (int) $idText;
$certificate = null;
$punongBarangay = '';

try {
    $stmt = $conn->prepare(
        'SELECT c.certificate_id, c.certificate_code, c.certificate_type, c.purpose, c.request_date,
                c.status, c.fee, c.official_receipt_number, c.release_date,
                r.resident_code, r.first_name, r.middle_name, r.last_name, r.suffix,
                r.birth_date, r.civil_status, r.house_number, r.street, r.purok, r.address
         FROM certificates c
         JOIN residents r ON r.resident_id = c.resident_id
         WHERE c.certificate_id = ? LIMIT 1'
    );
    $stmt->bind_param('i', $certificateId);
    $stmt->execute();
    $certificate = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();

    // The signature line shows the first active Punong Barangay account.
    $captainResult = $conn->query(
        "SELECT full_name FROM users
         WHERE role = 'Punong Barangay' AND is_active = 1
         ORDER BY user_id ASC LIMIT 1"
    );
    $captainRow = $captainResult->fetch_assoc();
    $captainResult->free();
    $punongBarangay = $captainRow ? trim((string) $captainRow['full_name']) : '';
} catch (Throwable $e) {
    error_log('Certificate could not be loaded for printing: ' . $e->getMessage());
    bms_print_problem(503, 'The certificate could not be loaded right now. Please try again.');
}

if (!$certificate) {
    bms_print_problem(404, 'This certificate could not be found.');
}

if ($certificate['status'] !== 'Released') {
    bms_print_problem(409, 'Certificate ' . $certificate['certificate_code'] . ' has not been issued yet, so it cannot be printed. Issue it first on the Certificates page.');
}


// ============================================================
// DETAILS USED IN THE WORDING
// ============================================================

$info = bms_info();

$cityLine = preg_match('/^(.*\S)\s+City$/i', (string) $info['city'], $cityMatch)
    ? 'City of ' . $cityMatch[1]
    : (string) $info['city'];

$residentName = bms_full_name($certificate);
$residentNameCaps = bms_upper($residentName);

$issuedDate = bms_parse_date(substr((string) $certificate['release_date'], 0, 10));
$issuedDay = $issuedDate ? bms_ordinal((int) $issuedDate->format('j')) : '';
$issuedMonthYear = $issuedDate ? $issuedDate->format('F, Y') : '';
$issuedLong = $issuedDate ? $issuedDate->format('F j, Y') : '';

$age = bms_age($certificate['birth_date'] ?? null, $issuedDate ?: null);
$civilStatus = trim((string) ($certificate['civil_status'] ?? ''));
$streetAddress = bms_resident_address($certificate);
$fullAddress = ($streetAddress !== '' ? $streetAddress . ', ' : '')
    . 'Barangay ' . $info['barangay'] . ', ' . $info['city'];

$type = (string) $certificate['certificate_type'];
$purpose = trim((string) $certificate['purpose']);
$fee = (float) $certificate['fee'];
$receipt = trim((string) ($certificate['official_receipt_number'] ?? ''));


// ============================================================
// CERTIFICATE WORDING
// Change the sentences below if the barangay uses different wording.
// Every value that comes from the database is escaped with bms_h().
// ============================================================

$who = '<strong>' . bms_h($residentNameCaps) . '</strong>'
    . ($age !== null ? ', ' . (int) $age . ' years old' : '')
    . ($civilStatus !== '' ? ', ' . bms_h($civilStatus) : '');

$purposeSentence = 'upon the request of the above-named person for <strong>'
    . bms_h($purpose) . '</strong> purposes.';

switch ($type) {

    case 'Barangay Clearance':
        $title = 'Barangay Clearance';
        $paragraphs = [
            'This is to certify that ' . $who . ', is a resident of ' . bms_h($fullAddress) . '.',
            'Based on the records of this office, the above-named person has no pending case or derogatory record on file in this Barangay as of the date of issuance.',
            'This clearance is issued ' . $purposeSentence,
        ];
        break;

    case 'Certificate of Residency':
        $title = 'Certificate of Residency';
        $paragraphs = [
            'This is to certify that ' . $who . ', is a resident of ' . bms_h($fullAddress) . '.',
            'This certification is issued ' . $purposeSentence,
        ];
        break;

    case 'Certificate of Indigency':
        $title = 'Certificate of Indigency';
        $paragraphs = [
            'This is to certify that ' . $who . ', is a resident of ' . bms_h($fullAddress)
                . ' and belongs to one of the indigent families of this Barangay.',
            'This certification is issued ' . $purposeSentence,
        ];
        break;

    case 'Certificate of Good Moral Character':
        $title = 'Certificate of Good Moral Character';
        $paragraphs = [
            'This is to certify that ' . $who . ', is a resident of ' . bms_h($fullAddress)
                . ' and is known to this office as a person of good moral character and a law-abiding member of the community.',
            'This certification is issued ' . $purposeSentence,
        ];
        break;

    default:
        $title = $type !== '' ? $type : 'Certificate';
        $paragraphs = [
            'This is to certify that ' . $who . ', is a resident of ' . bms_h($fullAddress) . '.',
            'This certification is issued ' . $purposeSentence,
        ];
}

$issuedSentence = 'Issued this <strong>' . bms_h($issuedDay) . '</strong> day of <strong>'
    . bms_h($issuedMonthYear) . '</strong> at Barangay ' . bms_h($info['barangay']) . ', '
    . bms_h($info['city']) . ', Philippines.';

$pageTitle = $certificate['certificate_code'] . ' - ' . $type . ' - ' . $residentName;

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= bms_h($pageTitle) ?></title>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: #e9eef6;
            color: #111827;
            font-family: "Times New Roman", Times, serif;
        }

        .toolbar {
            position: sticky;
            top: 0;
            z-index: 5;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 10px;
            padding: 12px 24px;
            background: #031d43;
            color: white;
            font-family: Arial, Helvetica, sans-serif;
            font-size: 13px;
        }

        .toolbar a {
            color: #cfe0ff;
            text-decoration: none;
        }

        .toolbar-actions {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 14px;
        }

        .toolbar small {
            color: #aac3ee;
            font-size: 12px;
        }

        .toolbar button {
            padding: 9px 18px;
            border: 0;
            border-radius: 8px;
            background: #155eef;
            color: white;
            font-family: inherit;
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
        }

        .sheet {
            width: 100%;
            max-width: 8.5in;
            min-height: 10.2in;
            margin: 24px auto;
            padding: 0.8in 0.9in;
            background: white;
            box-shadow: 0 10px 35px rgba(15, 39, 72, .18);
            display: flex;
            flex-direction: column;
        }

        .letterhead {
            display: grid;
            grid-template-columns: 96px 1fr 96px;
            align-items: center;
            gap: 10px;
            padding-bottom: 14px;
            border-bottom: 3px double #111827;
            text-align: center;
            line-height: 1.35;
        }

        .letterhead img {
            width: 92px;
            height: 92px;
            object-fit: contain;
        }

        .letterhead .small-line {
            font-size: 14px;
        }

        .letterhead .barangay-line {
            margin-top: 4px;
            font-size: 22px;
            font-weight: 700;
            letter-spacing: .06em;
        }

        .letterhead .office-line {
            font-size: 14px;
            font-weight: 700;
            letter-spacing: .04em;
        }

        h1 {
            margin: 38px 0 30px;
            text-align: center;
            font-size: 26px;
            letter-spacing: .1em;
            text-transform: uppercase;
        }

        .salutation {
            margin: 0 0 22px;
            font-weight: 700;
        }

        .body p {
            margin: 0 0 18px;
            font-size: 17px;
            line-height: 1.85;
            text-align: justify;
            text-indent: 0.6in;
        }

        .issued-line {
            margin-top: 26px;
        }

        .signature-area {
            margin-top: auto;
            padding-top: 60px;
            display: flex;
            align-items: flex-end;
            justify-content: space-between;
            gap: 20px;
        }

        .record-box {
            font-family: Arial, Helvetica, sans-serif;
            font-size: 12px;
            line-height: 1.8;
            color: #374151;
        }

        .record-box strong {
            color: #111827;
        }

        .signature {
            min-width: 3in;
            text-align: center;
        }

        .signature .name {
            padding-top: 6px;
            border-top: 1px solid #111827;
            font-size: 17px;
            font-weight: 700;
            text-transform: uppercase;
        }

        .signature .role {
            font-size: 14px;
        }

        .seal-note {
            margin-top: 26px;
            text-align: center;
            font-family: Arial, Helvetica, sans-serif;
            font-size: 11px;
            color: #6b7280;
        }

        @media (max-width: 700px) {
            .sheet {
                margin: 0;
                padding: 28px 20px;
                box-shadow: none;
            }

            .letterhead {
                grid-template-columns: 64px 1fr;
            }

            .letterhead img {
                width: 60px;
                height: 60px;
            }

            .letterhead .spacer {
                display: none;
            }

            .signature-area {
                flex-direction: column;
                align-items: stretch;
            }
        }

        @media print {
            body {
                background: white;
            }

            .toolbar {
                display: none;
            }

            .sheet {
                max-width: none;
                min-height: 0;
                height: auto;
                margin: 0;
                padding: 0;
                box-shadow: none;
            }

            @page {
                margin: 18mm;
            }
        }
    </style>
</head>

<body>

    <div class="toolbar">
        <a href="certificates.php">&larr; Back to Certificates</a>
        <div class="toolbar-actions">
            <small>To keep a PDF copy, click Print and choose “Save as PDF” as the printer.</small>
            <button type="button" id="printButton">Print / Save as PDF</button>
        </div>
    </div>

    <div class="sheet">

        <div class="letterhead">
            <img src="../images/barangay%20logo.png" alt="Barangay seal">
            <div>
                <div class="small-line"><?= bms_h($info['country']) ?></div>
                <div class="small-line">Province of <?= bms_h($info['province']) ?></div>
                <div class="small-line"><?= bms_h($cityLine) ?></div>
                <div class="barangay-line">BARANGAY <?= bms_h(bms_upper((string) $info['barangay'])) ?></div>
                <div class="office-line">OFFICE OF THE PUNONG BARANGAY</div>
            </div>
            <div class="spacer"></div>
        </div>

        <h1><?= bms_h($title) ?></h1>

        <div class="body">
            <p class="salutation" style="text-indent:0">TO WHOM IT MAY CONCERN:</p>

            <?php foreach ($paragraphs as $paragraph): ?>
                <p><?= $paragraph /* already escaped above */ ?></p>
            <?php endforeach; ?>

            <p class="issued-line"><?= $issuedSentence /* already escaped above */ ?></p>
        </div>

        <div class="signature-area">

            <div class="record-box">
                <div>Certificate No.: <strong><?= bms_h($certificate['certificate_code']) ?></strong></div>
                <div>Date Issued: <strong><?= bms_h($issuedLong) ?></strong></div>
                <?php if ($receipt !== ''): ?>
                    <div>O.R. No.: <strong><?= bms_h($receipt) ?></strong></div>
                <?php endif; ?>
                <?php if ($fee > 0): ?>
                    <div>Amount Paid: <strong><?= bms_h(bms_money($fee)) ?></strong></div>
                <?php endif; ?>
            </div>

            <div class="signature">
                <div class="name"><?= $punongBarangay !== '' ? bms_h($punongBarangay) : '&nbsp;' ?></div>
                <div class="role">Punong Barangay</div>
            </div>

        </div>

        <div class="seal-note">Not valid without the official dry seal of the Barangay.</div>

    </div>

    <script>
        document.getElementById('printButton').addEventListener('click', function () {
            window.print();
        });
    </script>

</body>
</html>
