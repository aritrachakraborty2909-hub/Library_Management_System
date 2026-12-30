<?php
require_once 'config/db.php';
require_once 'services/AccountService.php';

// Redirect home if already logged in
if (isset($_SESSION['member_id'])) {
    header("Location: index.php");
    exit;
}

// Staff Referral Codes loaded from .env (fail-closed if unset)
$staffReferralCodes = array_filter([
    'Librarian' => trim((string)($_ENV['LIBRARIAN_REFERRAL_CODE'] ?? getenv('LIBRARIAN_REFERRAL_CODE') ?: '')),
    'Cataloger' => trim((string)($_ENV['CATALOGER_REFERRAL_CODE'] ?? getenv('CATALOGER_REFERRAL_CODE') ?: '')),
], static fn(string $code): bool => $code !== '');

$error        = '';
$oldFullName  = '';
$oldEmail     = '';
$oldPhone     = '';
$oldRole      = 'Member';
$oldReferral  = '';

// Handle Registration submission (Module 0.1.2 Register Member)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $error = 'Invalid or expired form session. Please refresh and try again.';
    } else {
        $oldFullName     = trim($_POST['full_name'] ?? '');
        $oldEmail        = trim($_POST['email'] ?? '');
        $oldPhone        = trim($_POST['phone_number'] ?? '');
        $oldRole         = trim($_POST['role'] ?? 'Member');
        $oldReferral     = trim($_POST['referral_code'] ?? '');
        $password        = $_POST['password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';

        $allowedRoles = ['Member', 'Librarian', 'Cataloger'];

        if (!in_array($oldRole, $allowedRoles, true)) {
            $error = 'Please select a valid role.';
        } elseif ($oldPhone !== '' && !preg_match('/^\d{10}$/', $oldPhone)) {
            $error = 'Mobile number must be exactly 10 digits.';
        } elseif (!preg_match('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[\W_]).{8,}$/', $password)) {
            $error = 'Password must be at least 8 characters long and include at least one uppercase letter, one lowercase letter, one number, and one special character.';
        } elseif ($password !== $confirmPassword) {
            $error = 'Passwords do not match. Please re-enter them.';
        } else {
            // Check if email already exists before proceeding to payment or direct registration
            $dupStmt = $pdo->prepare("SELECT member_id FROM members WHERE LOWER(email) = LOWER(:email) LIMIT 1");
            $dupStmt->execute([':email' => $oldEmail]);
            if ($dupStmt->fetch()) {
                $error = 'An account with this email address already exists.';
            } elseif (in_array($oldRole, ['Librarian', 'Cataloger'], true)) {
                // Staff registration requires valid referral code configured in .env
                $expectedCode = $staffReferralCodes[$oldRole] ?? '';
                if ($expectedCode === '') {
                    $error = "Staff registration for the {$oldRole} role is currently disabled.";
                } elseif ($oldReferral === '' || !hash_equals($expectedCode, $oldReferral)) {
                    $error = "Invalid or missing referral code for the {$oldRole} role.";
                } else {
                    // Direct staff registration (bypass payment gateway)
                    $hash = password_hash($password, PASSWORD_DEFAULT);
                    $insStmt = $pdo->prepare("
                        INSERT INTO members (full_name, email, phone_number, password_hash, role, account_status, expiry_date)
                        VALUES (:full_name, :email, :phone_number, :password_hash, :role, 'Active', (CURRENT_DATE + INTERVAL '10 years'))
                    ");
                    $insStmt->execute([
                        ':full_name'     => $oldFullName,
                        ':email'         => $oldEmail,
                        ':phone_number'  => $oldPhone !== '' ? $oldPhone : null,
                        ':password_hash' => $hash,
                        ':role'          => $oldRole,
                    ]);

                    header("Location: login.php?registered=1");
                    exit;
                }
            } else {
                // Library Member -> store validated details in session and redirect to Payment Gateway
                $_SESSION['pending_registration'] = [
                    'full_name'    => $oldFullName,
                    'email'        => $oldEmail,
                    'phone_number' => $oldPhone,
                    'password'     => $password,
                    'role'         => 'Member',
                ];

                header("Location: payment_gateway.php?purpose=registration");
                exit;
            }
        }
    }
}
?>
<!doctype html>
<html lang="en">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>Sign Up | The Reading Room</title>
    <link rel="stylesheet" href="assets/style.css?v=22" />
    <link rel="icon" type="image/png" href="assets/favicon.png?v=1">
    <link rel="apple-touch-icon" href="assets/favicon.png?v=1">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Libre+Baskerville:ital,wght@0,400;1,400&display=swap" rel="stylesheet">
  </head>
  <body>
    <div class="reading-room">
      <!-- Left Editorial Panel (Sign Up Copy) -->
      <aside class="editorial">
        <header class="brand">
          <a href="index.php" class="brand-link">
            <strong>THE READING ROOM</strong><br />
            <span>YOUR NEXT CHAPTER AWAITS</span>
          </a>
        </header>

        <section class="editorial-intro">
          <p class="eyebrow">02&nbsp;&nbsp;/&nbsp;&nbsp;BECOME A MEMBER</p>
          <h1>
            Every reader<br />
            belongs here.
          </h1>
          <p class="intro-copy">
            Create your account and make room for new ideas, old favourites, and unexpected discoveries.
          </p>
        </section>

        <section class="shelves" aria-label="From the shelves">
          <h2>FROM THE SHELVES</h2>
          <ol>
            <li>
              <span class="book-number">01</span>
              <div>
                <h3>Pride and Prejudice</h3>
                <p>Jane Austen</p>
              </div>
            </li>
            <li>
              <span class="book-number">02</span>
              <div>
                <h3>The Secret Garden</h3>
                <p>Frances Hodgson Burnett</p>
              </div>
            </li>
            <li>
              <span class="book-number">03</span>
              <div>
                <h3>A Room of One’s Own</h3>
                <p>Virginia Woolf</p>
              </div>
            </li>
          </ol>
        </section>

        <footer class="editorial-footer">
          <em>A little curiosity. A lifetime of discovery.</em>
          <span>THE READING ROOM&nbsp;&nbsp;/&nbsp;&nbsp;OPEN TO EVERY MIND</span>
        </footer>
      </aside>

      <!-- Right Account Panel: Sign Up View -->
      <main class="account-panel signup-panel">
        <p class="page-crumb">THE READING ROOM&nbsp;&nbsp;/&nbsp;&nbsp;NEW MEMBERSHIP</p>
        
        <form class="account-form signup-form" method="POST" action="register.php">
          <?= csrfField() ?>
          <p class="form-eyebrow">A NEW CHAPTER STARTS HERE</p>
          <h2>Join the READING ROOM.</h2>
          <p class="form-intro">A few details, and you’re part of the story.</p>

          <?php if ($error): ?>
            <div class="alert-banner alert-error"><?= htmlspecialchars($error) ?></div>
          <?php endif; ?>

          <div class="signup-fields">
            <label class="field full-width">
              <span>Full name</span>
              <input type="text" name="full_name" value="<?= htmlspecialchars($oldFullName) ?>" placeholder="Enter your full name" required />
            </label>

            <label class="field">
              <span>Email ID</span>
              <input type="email" name="email" value="<?= htmlspecialchars($oldEmail) ?>" placeholder="you@example.com" required />
            </label>

            <label class="field">
              <span>Phone number</span>
              <input
                type="tel"
                name="phone_number"
                value="<?= htmlspecialchars($oldPhone) ?>"
                placeholder="Enter 10-digit mobile number"
                inputmode="numeric"
                maxlength="10"
                pattern="\d{10}"
                title="Mobile number must be exactly 10 digits"
                oninput="this.value = this.value.replace(/\D/g, '').slice(0, 10);"
              />
            </label>

            <label class="field full-width">
              <span>Select Role</span>
              <select id="role-select" name="role" onchange="toggleReferralField()" required>
                <option value="Member" <?= $oldRole === 'Member' ? 'selected' : '' ?>>Library Member </option>
                <option value="Librarian" <?= $oldRole === 'Librarian' ? 'selected' : '' ?>>Librarian</option>
                <option value="Cataloger" <?= $oldRole === 'Cataloger' ? 'selected' : '' ?>>Cataloger</option>
              </select>
            </label>

            <label class="field full-width <?= $oldRole === 'Member' ? 'hidden' : '' ?>" id="referral-field-wrap">
              <span>Staff Referral Code (Bypasses Membership Fee)</span>
              <input
                type="text"
                id="referral-code-input"
                name="referral_code"
                value="<?= htmlspecialchars($oldReferral) ?>"
                placeholder="Enter authorized staff referral code"
                <?= $oldRole !== 'Member' ? 'required' : '' ?>
              />
            </label>

            <div class="field full-width">
              <span>Enter New Password</span>
              <div class="password-wrapper">
                <input
                  type="password"
                  id="register-password"
                  name="password"
                  placeholder="Enter new password"
                  minlength="8"
                  pattern="(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[\W_]).{8,}"
                  title="Must contain at least 8 characters, including 1 uppercase letter, 1 lowercase letter, 1 number, and 1 special character."
                  required
                />
                <button
                  type="button"
                  class="toggle-password-btn"
                  onclick="togglePassword('register-password', this)"
                  aria-label="Show password"
                >
                  <svg class="eye-open hidden" xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                    <circle cx="12" cy="12" r="3"></circle>
                  </svg>
                  <svg class="eye-closed" xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path>
                    <line x1="1" y1="1" x2="23" y2="23"></line>
                  </svg>
                </button>
              </div>
              <small class="field-hint">
                At least 8 characters with 1 uppercase, 1 lowercase, 1 number &amp; 1 special character.
              </small>
            </div>

            <div class="field full-width">
              <span>Confirm New Password</span>
              <div class="password-wrapper">
                <input
                  type="password"
                  id="confirm-password"
                  name="confirm_password"
                  placeholder="Re-enter your new password"
                  minlength="8"
                  required
                />
                <button
                  type="button"
                  class="toggle-password-btn"
                  onclick="togglePassword('confirm-password', this)"
                  aria-label="Show password"
                >
                  <svg class="eye-open hidden" xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                    <circle cx="12" cy="12" r="3"></circle>
                  </svg>
                  <svg class="eye-closed" xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path>
                    <line x1="1" y1="1" x2="23" y2="23"></line>
                  </svg>
                </button>
              </div>
            </div>
          </div>
          
          <button class="primary-button" type="submit" id="register-submit-btn">
            <?= $oldRole === 'Member' ? 'Proceed to Membership Payment' : 'Create Staff Account' ?>
          </button>
          
          <div class="member-link">
            <span>Already a member?</span>
            <a href="login.php">Log in</a>
          </div>
          <p class="privacy-note">Your details are used to manage your library membership.</p>
        </form>
      </main>
    </div>

    <script>
      function toggleReferralField() {
        const roleSelect    = document.getElementById('role-select');
        const referralWrap  = document.getElementById('referral-field-wrap');
        const referralInput = document.getElementById('referral-code-input');
        const submitBtn     = document.getElementById('register-submit-btn');
        const isStaffRole   = (roleSelect.value === 'Librarian' || roleSelect.value === 'Cataloger');

        if (isStaffRole) {
          referralWrap.classList.remove('hidden');
          referralInput.required = true;
          submitBtn.textContent = 'Create Staff Account';
        } else {
          referralWrap.classList.add('hidden');
          referralInput.required = false;
          referralInput.value = '';
          submitBtn.textContent = 'Proceed to Membership Payment';
        }
      }

      function togglePassword(inputId, btn) {
        const targetInput = document.getElementById(inputId);
        const shouldShow  = targetInput.type === 'password';

        document.querySelectorAll('.password-wrapper').forEach(wrapper => {
          const input     = wrapper.querySelector('input');
          const toggleBtn = wrapper.querySelector('.toggle-password-btn');
          const eyeOpen   = toggleBtn.querySelector('.eye-open');
          const eyeClosed = toggleBtn.querySelector('.eye-closed');

          input.type = 'password';
          eyeOpen.classList.add('hidden');
          eyeClosed.classList.remove('hidden');
          toggleBtn.setAttribute('aria-label', 'Show password');
        });

        if (shouldShow) {
          targetInput.type = 'text';
          btn.querySelector('.eye-open').classList.remove('hidden');
          btn.querySelector('.eye-closed').classList.add('hidden');
          btn.setAttribute('aria-label', 'Hide password');
        }
      }

      toggleReferralField();
    </script>
  </body>
</html>