<?php
// membership.php
// Displays current membership status, validity, billing history, PDF receipt downloads, and renewal/extension options (Member POV only)
require_once __DIR__ . '/config/db.php';

if (!isset($_SESSION['member_id'])) {
    header('Location: login.php');
    exit;
}

if (($_SESSION['role'] ?? 'Member') !== 'Member') {
    header('Location: profile.php');
    exit;
}

/**
 * Generates and streams a clean, standards-compliant PDF 1.4 receipt
 * for any historical or current membership transaction.
 */
function streamMemberTransactionReceiptPdf(array $r): void
{
    $esc = static function (string $text): string {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
        if ($ascii === false) {
            $ascii = preg_replace('/[^\x20-\x7E]/', '', $text);
        }
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $ascii);
    };

    $ops  = [];
    // Header Banner (Deep Navy #1E3A5F)
    $ops[] = "0.118 0.227 0.373 rg";
    $ops[] = "45 705 522 82 re f";

    // Library Title & Subtitle in White
    $ops[] = "1 1 1 rg";
    $ops[] = "BT /F2 20 Tf 65 753 Td (" . $esc('THE READING ROOM') . ") Tj ET";
    $ops[] = "0.953 0.906 0.796 rg";
    $ops[] = "BT /F1 10 Tf 65 733 Td (" . $esc('DIGITAL LIBRARY & ARCHIVES  |  OFFICIAL PAYMENT RECEIPT') . ") Tj ET";
    $ops[] = "BT /F1 9 Tf 65 717 Td (" . $esc('Status: CONFIRMED & PAID') . ") Tj ET";

    // Outer Receipt Card Border
    $ops[] = "0.796 0.835 0.882 RG 1 w";
    $ops[] = "45 345 522 342 re S";

    // Section Heading
    $ops[] = "0.118 0.227 0.373 rg";
    $ops[] = "BT /F2 13 Tf 65 658 Td (" . $esc('Membership Transaction Details') . ") Tj ET";

    // Divider line
    $ops[] = "0.85 0.88 0.92 RG 0.8 w";
    $ops[] = "65 646 m 547 646 l S";

    $rows = [
        ['Receipt Reference',      $r['receipt_ref'] ?? '-'],
        ['Transaction Date',       $r['paid_at'] ?? '-'],
        ['Member Name',            $r['payer_name'] ?? '-'],
        ['Email Address',          $r['payer_email'] ?? '-'],
        ['Payment Purpose',        $r['purpose_label'] ?? '-'],
        ['Selected Plan',          $r['plan_label'] ?? '-'],
        ['Payment Mode',           $r['payment_mode'] ?? '-'],
        ['Membership Validity',    $r['valid_until'] ?? '-'],
    ];

    $y = 622;
    foreach ($rows as [$label, $val]) {
        $ops[] = "0.35 0.42 0.50 rg";
        $ops[] = "BT /F1 10.5 Tf 65 {$y} Td (" . $esc($label) . ") Tj ET";
        $ops[] = "0.06 0.09 0.16 rg";
        $ops[] = "BT /F2 10.5 Tf 255 {$y} Td (" . $esc($val) . ") Tj ET";

        $lineY = $y - 10;
        $ops[] = "0.91 0.93 0.96 RG 0.5 w";
        $ops[] = "65 {$lineY} m 547 {$lineY} l S";
        $y -= 28;
    }

    // Highlighted Total Paid Bar
    $ops[] = "0.933 0.949 0.969 rg";
    $ops[] = "65 362 482 34 re f";
    $ops[] = "0.118 0.227 0.373 rg";
    $ops[] = "BT /F2 12 Tf 78 375 Td (" . $esc('TOTAL AMOUNT PAID') . ") Tj ET";
    $ops[] = "0.118 0.376 0.286 rg";
    $ops[] = "BT /F2 13 Tf 255 375 Td (" . $esc('INR ' . $r['amount_formatted']) . ") Tj ET";

    // Footer Note
    $ops[] = "0.40 0.46 0.54 rg";
    $ops[] = "BT /F1 9 Tf 45 318 Td (" . $esc('This is a computer-generated receipt from The Reading Room Library Management System.') . ") Tj ET";
    $ops[] = "BT /F1 9 Tf 45 304 Td (" . $esc('Thank you for being a valued reader. Present your Receipt Reference for any membership queries.') . ") Tj ET";

    $stream = implode("\n", $ops) . "\n";

    $objects = [
        1 => "<< /Type /Catalog /Pages 2 0 R >>",
        2 => "<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
        3 => "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R /F2 5 0 R >> >> /Contents 6 0 R >>",
        4 => "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>",
        5 => "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>",
        6 => "<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "endstream",
    ];

    $pdf     = "%PDF-1.4\n";
    $offsets = [0];

    foreach ($objects as $num => $body) {
        $offsets[$num] = strlen($pdf);
        $pdf .= "{$num} 0 obj\n{$body}\nendobj\n";
    }

    $xrefOffset = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objects) + 1) . "\n";
    $pdf .= "0000000000 65535 f \n";
    for ($i = 1; $i <= count($objects); $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
    }

    $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\n";
    $pdf .= "startxref\n{$xrefOffset}\n%%EOF";

    $safeRef  = preg_replace('/[^A-Za-z0-9\-]/', '', $r['receipt_ref'] ?? 'Receipt');
    $filename = "The_Reading_Room_Receipt_{$safeRef}.pdf";

    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($pdf));
    header('Cache-Control: private, max-age=0, must-revalidate');
    echo $pdf;
    exit;
}

$memberId = (int) $_SESSION['member_id'];

// Fetch member record
$stmt = $pdo->prepare("
    SELECT member_id, full_name, email, phone_number, role, account_status, expiry_date, created_at
    FROM members
    WHERE member_id = :id AND role = 'Member'
    LIMIT 1
");
$stmt->execute([':id' => $memberId]);
$member = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$member) {
    header('Location: logout.php');
    exit;
}

// Fetch transaction history (most recent first)
$txStmt = $pdo->prepare("
    SELECT *
    FROM transactions
    WHERE member_id = :id
    ORDER BY transaction_id DESC
");
$txStmt->execute([':id' => $memberId]);
$transactions = $txStmt->fetchAll(PDO::FETCH_ASSOC);

// Handle on-demand PDF receipt download for any transaction belonging to this member
if (isset($_GET['download_tx'])) {
    $requestedTxId = (int) $_GET['download_tx'];
    $matchedTx     = null;
    $isLatestTx    = false;

    foreach ($transactions as $idx => $row) {
        if ((int) ($row['transaction_id'] ?? 0) === $requestedTxId) {
            $matchedTx  = $row;
            $isLatestTx = ($idx === 0);
            break;
        }
    }

    if (!$matchedTx) {
        header('Location: membership.php');
        exit;
    }

    $rawMethod   = (string) ($matchedTx['payment_method'] ?? 'Online Payment');
    $paymentMode = $rawMethod;
    $planLabel   = 'Standard Digital Borrowing Pass';

    if (strpos($rawMethod, ' - ') !== false) {
        [$paymentMode, $planLabel] = array_map('trim', explode(' - ', $rawMethod, 2));
    }

    $rawDate     = $matchedTx['transaction_date'] ?? $matchedTx['payment_date'] ?? $matchedTx['created_at'] ?? $matchedTx['paid_at'] ?? null;
    $formattedDt = !empty($rawDate) ? date('M d, Y', strtotime($rawDate)) : date('M d, Y');

    $paymentType  = (string) ($matchedTx['payment_type'] ?? 'Membership');
    $purposeLabel = strcasecmp($paymentType, 'Registration') === 0
        ? 'New Membership Registration'
        : 'Membership Renewal / Extension';

    $validityText = ($isLatestTx && !empty($member['expiry_date']))
        ? 'Active until ' . date('M d, Y', strtotime($member['expiry_date']))
        : 'Recorded on ' . $formattedDt;

    streamMemberTransactionReceiptPdf([
        'receipt_ref'      => (string) ($matchedTx['gateway_ref_id'] ?? ('TX-' . $requestedTxId)),
        'paid_at'          => $formattedDt,
        'payer_name'       => (string) $member['full_name'],
        'payer_email'      => (string) $member['email'],
        'purpose_label'    => $purposeLabel,
        'plan_label'       => $planLabel,
        'payment_mode'     => $paymentMode,
        'amount_formatted' => number_format((float) ($matchedTx['amount'] ?? 0), 2),
        'valid_until'      => $validityText,
    ]);
}

// Calculate membership validity & status
$todayTs   = strtotime(date('Y-m-d'));
$expiryRaw = $member['expiry_date'] ?? null;
$expiryTs  = $expiryRaw ? strtotime($expiryRaw) : false;
$isExpired = ($expiryTs === false || $expiryTs < $todayTs || ($member['account_status'] ?? '') !== 'Active');
$daysLeft  = ($expiryTs !== false) ? (int) floor(($expiryTs - $todayTs) / 86400) : 0;

// Extract last purchased plan name from most recent transaction if available
$lastPlanLabel = 'Standard Digital Borrowing Pass';
if (!empty($transactions[0]['payment_method'])) {
    $pm = $transactions[0]['payment_method'];
    if (strpos($pm, ' - ') !== false) {
        [, $extractedPlan] = explode(' - ', $pm, 2);
        $lastPlanLabel = trim($extractedPlan);
    }
}

$firstInitial = strtoupper(mb_substr(trim($member['full_name']), 0, 1));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Membership — The Reading Room</title>
    <link rel="stylesheet" href="assets/style.css?v=30">
    <link rel="icon" type="image/png" href="assets/favicon.png?v=1">
    <link rel="apple-touch-icon" href="assets/favicon.png?v=1">
    <script>
      (function() {
        const savedTheme = localStorage.getItem('rr_theme') || 'default';
        if (savedTheme !== 'default') {
          document.documentElement.setAttribute('data-theme', savedTheme);
        }
      })();
    </script>
</head>
<body>

<nav class="navbar">
    <div class="brand">THE READING ROOM</div>
    <div>
        <a href="index.php">Home</a>
        <a href="browse.php">Browse Books</a>
        <a href="my_loans.php">My Loans</a>
        <a href="profile.php" class="nav-profile-pill">
            <span class="nav-avatar-fallback"><?= htmlspecialchars($firstInitial) ?></span>
            <?= htmlspecialchars($member['full_name']) ?>
        </a>
        <a href="logout.php">Logout</a>
    </div>
</nav>

<main class="container mem-page-container">

    <div class="mem-top-bar">
        <a href="profile.php" class="btn btn-outline">&larr; Back to Profile</a>
    </div>

    <!-- Hero Banner -->
    <section class="profile-banner mem-hero">
        <div class="profile-banner-overlay">
            <span class="profile-banner-tag">LIBRARY PASS &amp; BILLING</span>
            <h1>MY MEMBERSHIP</h1>
            <p>View your active borrowing pass validity, included privileges, and extend your membership anytime.</p>
        </div>
    </section>

    <!-- Primary Membership Overview + Extend/Renew Card -->
    <section class="card mem-overview-card">
        <div class="mem-header-row">
            <div>
                <span class="landing-eyebrow">CURRENT PASS DETAILS</span>
                <h2 class="mem-title"><?= htmlspecialchars($member['full_name']) ?></h2>
                <p class="mem-subtext">
                    Member ID: <strong>#<?= str_pad((string) $member['member_id'], 4, '0', STR_PAD_LEFT) ?></strong>
                    &bull; <?= htmlspecialchars($member['email']) ?>
                </p>
            </div>

            <div>
                <?php if ($isExpired): ?>
                    <span class="mem-status-pill mem-status-expired">Expired</span>
                <?php else: ?>
                    <span class="mem-status-pill mem-status-active">Active Pass</span>
                <?php endif; ?>
            </div>
        </div>

        <!-- Key Metrics Grid -->
        <div class="mem-stats-grid">
            <div class="mem-stat-box">
                <span class="mem-stat-label">Last Selected Plan</span>
                <strong class="mem-stat-value"><?= htmlspecialchars($lastPlanLabel) ?></strong>
            </div>

            <div class="mem-stat-box">
                <span class="mem-stat-label">Valid Until</span>
                <strong class="mem-stat-value">
                    <?= $expiryTs !== false ? htmlspecialchars(date('M d, Y', $expiryTs)) : 'Not Set' ?>
                </strong>
            </div>

            <div class="mem-stat-box">
                <span class="mem-stat-label">Remaining Validity</span>
                <strong class="mem-stat-value <?= $isExpired ? 'text-danger' : '' ?>">
                    <?php if ($isExpired): ?>
                        0 Days (Renewal Needed)
                    <?php elseif ($daysLeft === 0): ?>
                        Expires Today
                    <?php else: ?>
                        <?= $daysLeft ?> <?= $daysLeft === 1 ? 'Day' : 'Days' ?> Left
                    <?php endif; ?>
                </strong>
            </div>

            <div class="mem-stat-box">
                <span class="mem-stat-label">Borrowing Allowance</span>
                <strong class="mem-stat-value">Up to 5 Books Simultaneously</strong>
            </div>
        </div>

        <!-- Renewal / Extension Callout -->
        <div class="mem-renew-box">
            <div class="mem-renew-info">
                <h3><?= $isExpired ? 'Renew Your Library Membership' : 'Extend Your Membership Validity' ?></h3>
                <p>
                    <?php if ($isExpired): ?>
                        Your borrowing pass has expired. Renew now to immediately restore full access to borrow and read digital books.
                    <?php else: ?>
                        Extending early adds your chosen duration directly onto your current expiry date
                        (<strong><?= htmlspecialchars(date('M d, Y', $expiryTs)) ?></strong>), so you never lose a single day.
                    <?php endif; ?>
                </p>
            </div>

            <form action="payment_gateway.php" method="GET" class="mem-renew-form">
                <input type="hidden" name="purpose" value="renewal">
                <select name="plan" aria-label="Select renewal plan" class="mem-plan-select">
                    <option value="monthly">1 Month — &#8377;50</option>
                    <option value="quarterly">Quarterly (3 Months) — &#8377;150</option>
                    <option value="half_yearly">Half-Yearly (6 Months) — &#8377;300</option>
                    <option value="yearly" selected>Full Year (12 Months) — &#8377;500</option>
                </select>
                <button type="submit" class="btn">
                    <?= $isExpired ? 'Renew Membership &rarr;' : 'Extend Membership &rarr;' ?>
                </button>
            </form>
        </div>
    </section>

    <!-- Transaction History Card -->
    <section class="card mem-history-card">
        <div class="mem-history-head">
            <h2>Membership Payment History</h2>
            <span class="mem-tx-count"><?= count($transactions) ?> <?= count($transactions) === 1 ? 'Transaction' : 'Transactions' ?></span>
        </div>

        <?php if (empty($transactions)): ?>
            <p class="mem-empty-msg">No payment records found for this account yet.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table>
                    <thead>
                        <tr>
                            <th>Reference ID</th>
                            <th>Type</th>
                            <th>Plan &amp; Mode</th>
                            <th>Amount</th>
                            <th>Date</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($transactions as $tx):
                            $txDate = $tx['transaction_date'] ?? $tx['payment_date'] ?? $tx['created_at'] ?? $tx['paid_at'] ?? null;
                            $txId   = (int) ($tx['transaction_id'] ?? 0);
                        ?>
                            <tr>
                                <td><code><?= htmlspecialchars($tx['gateway_ref_id'] ?? '-') ?></code></td>
                                <td><?= htmlspecialchars($tx['payment_type'] ?? '-') ?></td>
                                <td><?= htmlspecialchars($tx['payment_method'] ?? '-') ?></td>
                                <td><strong>&#8377;<?= number_format((float) ($tx['amount'] ?? 0), 2) ?></strong></td>
                                <td>
                                    <?= !empty($txDate)
                                        ? htmlspecialchars(date('M d, Y', strtotime($txDate)))
                                        : '-' ?>
                                </td>
                                <td>
                                    <span class="mem-status-pill mem-status-active">
                                        <?= htmlspecialchars($tx['status'] ?? 'Success') ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if ($txId > 0): ?>
                                        <a href="membership.php?download_tx=<?= $txId ?>" class="btn btn-outline btn-sm">
                                            &#8595; Receipt (PDF)
                                        </a>
                                    <?php else: ?>
                                        -
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

</main>

</body>
</html>