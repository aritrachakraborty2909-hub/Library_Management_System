<?php
// payment_gateway.php
// Dummy Payment Gateway for New Membership Registration & Expired Membership Renewal
require_once __DIR__ . '/config/db.php';

/**
 * Generates and streams a clean, standards-compliant PDF 1.4 receipt
 * without requiring third-party PHP/JS libraries.
 */
function streamReceiptPdf(array $r): void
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
        ['Receipt Reference', $r['receipt_ref'] ?? '-'],
        ['Transaction Date',  $r['paid_at'] ?? date('M d, Y h:i A')],
        ['Member Name',       $r['payer_name'] ?? '-'],
        ['Email Address',     $r['payer_email'] ?? '-'],
        ['Payment Purpose',   $r['purpose_label'] ?? '-'],
        ['Selected Plan',     $r['plan_label'] ?? '-'],
        ['Payment Mode',      $r['payment_mode'] ?? '-'],
        ['Membership Valid Until', $r['valid_until'] ?? '-'],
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

// Handle PDF Receipt Download Request
if (isset($_GET['download_receipt']) && $_GET['download_receipt'] === '1') {
    $savedReceipt = $_SESSION['last_payment_receipt'] ?? null;
    if (!$savedReceipt) {
        header('Location: index.php');
        exit;
    }
    streamReceiptPdf($savedReceipt);
}

$purpose = trim($_GET['purpose'] ?? ($_POST['purpose'] ?? 'registration'));

// Defined Membership Plans
$membershipPlans = [
    'monthly' => [
        'label'    => '1 Month Plan',
        'subtitle' => '1-Month Full Access (5 Concurrent Loans)',
        'price'    => 50.00,
        'interval' => '1 month',
        'php_span' => '+1 month',
    ],
    'quarterly' => [
        'label'    => 'Quarterly Plan (3 Months)',
        'subtitle' => '3-Month Full Access (5 Concurrent Loans)',
        'price'    => 150.00,
        'interval' => '3 months',
        'php_span' => '+3 months',
    ],
    'half_yearly' => [
        'label'    => 'Half-Yearly Plan (6 Months)',
        'subtitle' => '6-Month Full Access (5 Concurrent Loans)',
        'price'    => 300.00,
        'interval' => '6 months',
        'php_span' => '+6 months',
    ],
    'yearly' => [
        'label'    => 'Full Year Plan (12 Months)',
        'subtitle' => '1-Year Full Access (5 Concurrent Loans)',
        'price'    => 500.00,
        'interval' => '1 year',
        'php_span' => '+1 year',
    ],
];

$selectedPlanKey = trim($_POST['plan'] ?? ($_GET['plan'] ?? 'yearly'));
if (!isset($membershipPlans[$selectedPlanKey])) {
    $selectedPlanKey = 'yearly';
}
$activePlan = $membershipPlans[$selectedPlanKey];

$paymentSuccess = false;
$error          = '';
$receiptRef     = '';
$payerName      = '';
$payerEmail     = '';
$newExpiryDate  = '';
$baseExpiryDate = date('Y-m-d');

// 1. Validate Context Based on Purpose
if ($purpose === 'renewal') {
    if (!isset($_SESSION['member_id'])) {
        header('Location: login.php');
        exit;
    }

    $memberId = (int) $_SESSION['member_id'];
    $mStmt = $pdo->prepare("SELECT member_id, full_name, email, role, account_status, expiry_date FROM members WHERE member_id = :id LIMIT 1");
    $mStmt->execute([':id' => $memberId]);
    $member = $mStmt->fetch(PDO::FETCH_ASSOC);

    if (!$member) {
        header('Location: login.php');
        exit;
    }

    $payerName  = $member['full_name'];
    $payerEmail = $member['email'];

    if (!empty($member['expiry_date']) && strtotime($member['expiry_date']) > strtotime(date('Y-m-d'))) {
        $baseExpiryDate = $member['expiry_date'];
    }
} else {
    $purpose = 'registration';
    $pending = $_SESSION['pending_registration'] ?? null;

    if (!$pending && $_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Location: register.php');
        exit;
    }

    if ($pending) {
        $payerName  = $pending['full_name'];
        $payerEmail = $pending['email'];
    }
}

// 2. Process Dummy Payment Button Click
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'confirm_dummy_payment') {
    $paymentMethod = trim($_POST['payment_method'] ?? 'UPI');
    $receiptRef    = 'PAY-' . strtoupper(bin2hex(random_bytes(5)));
    $planFee       = $activePlan['price'];
    $pgInterval    = $activePlan['interval'];

    try {
        $pdo->beginTransaction();

        if ($purpose === 'registration') {
            $pending = $_SESSION['pending_registration'] ?? null;
            if (!$pending) {
                throw new RuntimeException('Registration session expired. Please fill out the sign-up form again.');
            }

            // Double-check duplicate email
            $dupStmt = $pdo->prepare("SELECT member_id FROM members WHERE LOWER(email) = LOWER(:email) LIMIT 1");
            $dupStmt->execute([':email' => $pending['email']]);
            if ($dupStmt->fetch()) {
                throw new RuntimeException('This email address is already registered.');
            }

            $passwordHash = password_hash($pending['password'], PASSWORD_DEFAULT);

            $insMember = $pdo->prepare("
                INSERT INTO members (full_name, email, phone_number, password_hash, role, account_status, expiry_date)
                VALUES (:full_name, :email, :phone_number, :password_hash, 'Member', 'Active', (CURRENT_DATE + CAST(:plan_interval AS INTERVAL))::date)
                RETURNING member_id, expiry_date
            ");
            $insMember->execute([
                ':full_name'     => $pending['full_name'],
                ':email'         => $pending['email'],
                ':phone_number'  => $pending['phone_number'] !== '' ? $pending['phone_number'] : null,
                ':password_hash' => $passwordHash,
                ':plan_interval' => $pgInterval,
            ]);
            $createdRow    = $insMember->fetch(PDO::FETCH_ASSOC);
            $newMemberId   = (int) $createdRow['member_id'];
            $newExpiryDate = $createdRow['expiry_date'];
            $payerName     = $pending['full_name'];
            $payerEmail    = $pending['email'];

            // Record transaction in D4 (transactions)
            $insTx = $pdo->prepare("
                INSERT INTO transactions (member_id, payment_type, amount, payment_method, gateway_ref_id, status)
                VALUES (:member_id, 'Registration', :amount, :payment_method, :gateway_ref_id, 'Success')
            ");
            $insTx->execute([
                ':member_id'      => $newMemberId,
                ':amount'         => $planFee,
                ':payment_method' => substr($paymentMethod . ' - ' . $activePlan['label'], 0, 40),
                ':gateway_ref_id' => $receiptRef,
            ]);

            unset($_SESSION['pending_registration']);
        } else {
            // Renewal for existing logged-in member
            $memberId = (int) $_SESSION['member_id'];

            $updMember = $pdo->prepare("
                UPDATE members
                SET account_status = 'Active',
                    expiry_date = (GREATEST(COALESCE(expiry_date, CURRENT_DATE), CURRENT_DATE) + CAST(:plan_interval AS INTERVAL))::date
                WHERE member_id = :id
                RETURNING expiry_date
            ");
            $updMember->execute([
                ':plan_interval' => $pgInterval,
                ':id'            => $memberId,
            ]);
            $newExpiryDate = (string) $updMember->fetchColumn();

            $insTx = $pdo->prepare("
                INSERT INTO transactions (member_id, payment_type, amount, payment_method, gateway_ref_id, status)
                VALUES (:member_id, 'Renewal', :amount, :payment_method, :gateway_ref_id, 'Success')
            ");
            $insTx->execute([
                ':member_id'      => $memberId,
                ':amount'         => $planFee,
                ':payment_method' => substr($paymentMethod . ' - ' . $activePlan['label'], 0, 40),
                ':gateway_ref_id' => $receiptRef,
            ]);
        }

        $pdo->commit();
        $paymentSuccess = true;

        // Store receipt payload in session for PDF download
        $_SESSION['last_payment_receipt'] = [
            'receipt_ref'      => $receiptRef,
            'paid_at'          => date('M d, Y h:i A'),
            'payer_name'       => $payerName,
            'payer_email'      => $payerEmail,
            'purpose_label'    => $purpose === 'registration' ? 'New Membership Registration' : 'Membership Renewal',
            'plan_label'       => $activePlan['label'],
            'payment_mode'     => $paymentMethod,
            'amount_formatted' => number_format($planFee, 2),
            'valid_until'      => date('M d, Y', strtotime($newExpiryDate)),
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = $e->getMessage();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Membership Payment Gateway — The Reading Room</title>
    <link rel="stylesheet" href="assets/style.css?v=26">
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
    <div class="brand">THE READING ROOM — SECURE CHECKOUT</div>
    <div>
        <a href="index.php">Home</a>
        <?php if (isset($_SESSION['member_id'])): ?>
            <a href="profile.php">Profile</a>
        <?php else: ?>
            <a href="register.php">Back to Sign Up</a>
        <?php endif; ?>
    </div>
</nav>

<main class="container pay-container">
    <section class="card pay-card">
        <?php if ($paymentSuccess): ?>
            <div class="pay-success-box">
                <div class="pay-check-badge">&#10003;</div>
                <span class="landing-eyebrow">TRANSACTION CONFIRMED</span>
                <h2>Payment Successful!</h2>
                <p class="pay-subtitle">
                    <?= $purpose === 'registration'
                        ? 'Your membership fee has been received and your Library Member account is now active.'
                        : 'Your membership has been renewed successfully.' ?>
                </p>

                <div class="pay-receipt-box">
                    <div class="pay-receipt-row">
                        <span>Receipt Reference</span>
                        <strong><code><?= htmlspecialchars($receiptRef) ?></code></strong>
                    </div>
                    <div class="pay-receipt-row">
                        <span>Member Name</span>
                        <strong><?= htmlspecialchars($payerName) ?></strong>
                    </div>
                    <div class="pay-receipt-row">
                        <span>Selected Plan</span>
                        <strong><?= htmlspecialchars($activePlan['label']) ?></strong>
                    </div>
                    <div class="pay-receipt-row">
                        <span>Amount Paid</span>
                        <strong>&#8377;<?= number_format($activePlan['price'], 2) ?></strong>
                    </div>
                    <div class="pay-receipt-row">
                        <span>Valid Until</span>
                        <strong><?= htmlspecialchars(date('M d, Y', strtotime($newExpiryDate))) ?></strong>
                    </div>
                </div>

                <div class="pay-success-actions">
                    <a href="payment_gateway.php?download_receipt=1" class="btn btn-outline btn-full-width">
                        &#8595; Download Receipt (PDF)
                    </a>

                    <?php if ($purpose === 'registration'): ?>
                        <a href="login.php?registered=1" class="btn btn-full-width">Proceed to Log In &rarr;</a>
                    <?php else: ?>
                        <a href="index.php" class="btn btn-full-width">Return to Library Shelves &rarr;</a>
                    <?php endif; ?>
                </div>
            </div>
        <?php else: ?>
            <span class="landing-eyebrow">
                <?= $purpose === 'registration' ? 'NEW MEMBERSHIP FEE' : 'MEMBERSHIP RENEWAL' ?>
            </span>
            <h2 class="pay-heading">Complete Your Membership Payment</h2>
            <p class="pay-subtitle">
                <?= $purpose === 'registration'
                    ? 'Choose a digital borrowing pass below (up to 5 books at a time).'
                    : 'Your library membership has expired. Select a renewal plan below to resume borrowing books.' ?>
            </p>

            <?php if ($error !== ''): ?>
                <div class="alert-banner alert-error"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <form method="POST" action="payment_gateway.php" class="pay-form">
                <input type="hidden" name="action" value="confirm_dummy_payment">
                <input type="hidden" name="purpose" value="<?= htmlspecialchars($purpose) ?>">

                <!-- Plan Selector Grid -->
                <div class="form-group">
                    <label>Choose Membership Plan</label>
                    <div class="pay-plan-grid">
                        <?php foreach ($membershipPlans as $planKey => $planInfo):
                            $expiryPreview = date('M d, Y', strtotime($planInfo['php_span'], strtotime($baseExpiryDate)));
                            $isChecked = ($planKey === $selectedPlanKey);
                        ?>
                            <label class="pay-plan-option <?= $isChecked ? 'is-selected' : '' ?>">
                                <input
                                    type="radio"
                                    name="plan"
                                    value="<?= htmlspecialchars($planKey) ?>"
                                    data-subtitle="<?= htmlspecialchars($planInfo['subtitle']) ?>"
                                    data-price="<?= number_format($planInfo['price'], 0) ?>"
                                    data-price-dec="<?= number_format($planInfo['price'], 2) ?>"
                                    data-expiry="<?= htmlspecialchars($expiryPreview) ?>"
                                    onchange="updateSelectedPlan(this)"
                                    <?= $isChecked ? 'checked' : '' ?>
                                >
                                <span class="pay-plan-title"><?= htmlspecialchars($planInfo['label']) ?></span>
                                <strong class="pay-plan-price">&#8377;<?= number_format($planInfo['price'], 0) ?></strong>
                                <span class="pay-plan-exp">Valid till <?= htmlspecialchars($expiryPreview) ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- Dynamic Summary Box -->
                <div class="pay-summary-box">
                    <div class="pay-receipt-row">
                        <span>Account Holder</span>
                        <strong><?= htmlspecialchars($payerName) ?></strong>
                    </div>
                    <div class="pay-receipt-row">
                        <span>Email Address</span>
                        <strong><?= htmlspecialchars($payerEmail) ?></strong>
                    </div>
                    <div class="pay-receipt-row">
                        <span>Membership Plan</span>
                        <strong id="summary-plan-subtitle"><?= htmlspecialchars($activePlan['subtitle']) ?></strong>
                    </div>
                    <div class="pay-receipt-row">
                        <span>Valid Until</span>
                        <strong id="summary-plan-expiry">
                            <?= htmlspecialchars(date('M d, Y', strtotime($activePlan['php_span'], strtotime($baseExpiryDate)))) ?>
                        </strong>
                    </div>
                    <div class="pay-receipt-row pay-total-row">
                        <span>Total Payable</span>
                        <strong>&#8377;<span id="summary-plan-total"><?= number_format($activePlan['price'], 2) ?></span></strong>
                    </div>
                </div>

                <div class="form-group">
                    <label for="payment_method">Select Payment Mode (Test Sandbox)</label>
                    <select id="payment_method" name="payment_method">
                        <option value="UPI">UPI (GPay / PhonePe / Paytm)</option>
                        <option value="Card">Debit / Credit Card</option>
                        <option value="Net Banking">Net Banking</option>
                    </select>
                </div>

                <button type="submit" class="btn btn-full-width pay-now-btn" id="pay-submit-btn">
                    Pay &#8377;<?= number_format($activePlan['price'], 0) ?> Rupees
                </button>
            </form>

            <p class="pay-sandbox-note">
                Sandbox Mode: Clicking the button simulates an instant successful payment and activates your membership immediately.
            </p>
        <?php endif; ?>
    </section>
</main>

<script>
  function updateSelectedPlan(radio) {
    document.querySelectorAll('.pay-plan-option').forEach(card => {
      card.classList.remove('is-selected');
    });
    radio.closest('.pay-plan-option').classList.add('is-selected');

    document.getElementById('summary-plan-subtitle').textContent = radio.dataset.subtitle;
    document.getElementById('summary-plan-expiry').textContent   = radio.dataset.expiry;
    document.getElementById('summary-plan-total').textContent    = radio.dataset.priceDec;
    document.getElementById('pay-submit-btn').textContent        = 'Pay \u20B9' + radio.dataset.price + ' Rupees';
  }
</script>

</body>
</html>