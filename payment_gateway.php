<?php
// payment_gateway.php
// Dummy Payment Gateway for New Membership Registration & Expired Membership Renewal
require_once __DIR__ . '/config/db.php';

$purpose       = trim($_GET['purpose'] ?? ($_POST['purpose'] ?? 'registration'));
$membershipFee = 499.00; // Annual membership fee in INR

$paymentSuccess = false;
$error          = '';
$receiptRef     = '';
$payerName      = '';
$payerEmail     = '';
$newExpiryDate  = '';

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
    $paymentMethod = trim($_POST['payment_method'] ?? 'UPI / Dummy Gateway');
    $receiptRef    = 'PAY-' . strtoupper(bin2hex(random_bytes(5)));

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
                VALUES (:full_name, :email, :phone_number, :password_hash, 'Member', 'Active', (CURRENT_DATE + INTERVAL '1 year'))
                RETURNING member_id, expiry_date
            ");
            $insMember->execute([
                ':full_name'     => $pending['full_name'],
                ':email'         => $pending['email'],
                ':phone_number'  => $pending['phone_number'] !== '' ? $pending['phone_number'] : null,
                ':password_hash' => $passwordHash,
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
                ':amount'         => $membershipFee,
                ':payment_method' => $paymentMethod,
                ':gateway_ref_id' => $receiptRef,
            ]);

            unset($_SESSION['pending_registration']);
        } else {
            // Renewal for existing logged-in member
            $memberId = (int) $_SESSION['member_id'];

            $updMember = $pdo->prepare("
                UPDATE members
                SET account_status = 'Active',
                    expiry_date = (GREATEST(COALESCE(expiry_date, CURRENT_DATE), CURRENT_DATE) + INTERVAL '1 year')::date
                WHERE member_id = :id
                RETURNING expiry_date
            ");
            $updMember->execute([':id' => $memberId]);
            $newExpiryDate = (string) $updMember->fetchColumn();

            $insTx = $pdo->prepare("
                INSERT INTO transactions (member_id, payment_type, amount, payment_method, gateway_ref_id, status)
                VALUES (:member_id, 'Renewal', :amount, :payment_method, :gateway_ref_id, 'Success')
            ");
            $insTx->execute([
                ':member_id'      => $memberId,
                ':amount'         => $membershipFee,
                ':payment_method' => $paymentMethod,
                ':gateway_ref_id' => $receiptRef,
            ]);
        }

        $pdo->commit();
        $paymentSuccess = true;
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
    <link rel="stylesheet" href="assets/style.css?v=22">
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
                        : 'Your annual membership has been renewed successfully.' ?>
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
                        <span>Payment Type</span>
                        <strong><?= $purpose === 'registration' ? 'New Annual Membership' : 'Annual Membership Renewal' ?></strong>
                    </div>
                    <div class="pay-receipt-row">
                        <span>Amount Paid</span>
                        <strong>&#8377;<?= number_format($membershipFee, 2) ?></strong>
                    </div>
                    <div class="pay-receipt-row">
                        <span>Valid Until</span>
                        <strong><?= htmlspecialchars(date('M d, Y', strtotime($newExpiryDate))) ?></strong>
                    </div>
                </div>

                <?php if ($purpose === 'registration'): ?>
                    <a href="login.php?registered=1" class="btn btn-full-width">Proceed to Log In &rarr;</a>
                <?php else: ?>
                    <a href="index.php" class="btn btn-full-width">Return to Library Shelves &rarr;</a>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <span class="landing-eyebrow">
                <?= $purpose === 'registration' ? 'NEW MEMBERSHIP FEE' : 'MEMBERSHIP RENEWAL' ?>
            </span>
            <h2 class="pay-heading">Complete Your Membership Payment</h2>
            <p class="pay-subtitle">
                <?= $purpose === 'registration'
                    ? 'Activate your 1-year digital borrowing pass (up to 5 books at a time).'
                    : 'Your library membership has expired. Renew now to resume borrowing books.' ?>
            </p>

            <?php if ($error !== ''): ?>
                <div class="alert-banner alert-error"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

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
                    <strong>1-Year Full Access (5 Concurrent Loans)</strong>
                </div>
                <div class="pay-receipt-row pay-total-row">
                    <span>Total Payable</span>
                    <strong>&#8377;<?= number_format($membershipFee, 2) ?></strong>
                </div>
            </div>

            <form method="POST" action="payment_gateway.php" class="pay-form">
                <input type="hidden" name="action" value="confirm_dummy_payment">
                <input type="hidden" name="purpose" value="<?= htmlspecialchars($purpose) ?>">

                <div class="form-group">
                    <label for="payment_method">Select Payment Mode (Test Sandbox)</label>
                    <select id="payment_method" name="payment_method">
                        <option value="UPI (Dummy Gateway)">UPI (GPay / PhonePe / Paytm)</option>
                        <option value="Debit / Credit Card (Dummy Gateway)">Debit / Credit Card</option>
                        <option value="Net Banking (Dummy Gateway)">Net Banking</option>
                    </select>
                </div>

                <button type="submit" class="btn btn-full-width pay-now-btn">
                    Pay &#8377;<?= number_format($membershipFee, 0) ?> Rupees
                </button>
            </form>

            <p class="pay-sandbox-note">
                Sandbox Mode: Clicking the button simulates an instant successful payment and activates your membership immediately.
            </p>
        <?php endif; ?>
    </section>
</main>

</body>
</html>