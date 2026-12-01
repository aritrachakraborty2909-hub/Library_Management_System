<?php
// read_book.php
require_once __DIR__ . '/config/db.php';

if (!isset($_SESSION['member_id'])) {
    header('Location: login.php');
    exit;
}

$memberId   = (int) $_SESSION['member_id'];
$role       = $_SESSION['role'] ?? 'Member';
$bookId     = isset($_GET['book_id']) ? (int) $_GET['book_id'] : 0;
$staffRoles = ['Librarian', 'Cataloger', 'System Manager'];
$isStaff    = in_array($role, $staffRoles, true);

if ($bookId <= 0) {
    header('Location: index.php');
    exit;
}

// Fetch book details (staff can also preview soft-deleted books from the workbench)
$sql = "
    SELECT book_id, book_index, title, author, genre_category, pdf_path, is_deleted 
    FROM books 
    WHERE book_id = :book_id
";
if (!$isStaff) {
    $sql .= " AND is_deleted = FALSE";
}
$sql .= " LIMIT 1";

$stmt = $pdo->prepare($sql);
$stmt->execute([':book_id' => $bookId]);
$book = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$book || empty($book['pdf_path'])) {
    die("Digital edition not available for this book.");
}

// Role-based access verification:
// - Staff (Librarian, Cataloger, System Manager): direct read/preview access
// - Member: requires an active Issued loan
$loanInfo = null;

if (!$isStaff) {
    if ($role !== 'Member') {
        header('Location: index.php');
        exit;
    }

    $loanStmt = $pdo->prepare("
        SELECT borrowing_id, issue_date, due_date 
        FROM borrowings 
        WHERE member_id = :member_id 
          AND book_id = :book_id 
          AND loan_status = 'Issued' 
          AND return_date IS NULL
        LIMIT 1
    ");
    $loanStmt->execute([
        ':member_id' => $memberId,
        ':book_id'   => $bookId
    ]);
    $loanInfo = $loanStmt->fetch(PDO::FETCH_ASSOC);

    if (!$loanInfo) {
        header('Location: my_loans.php?error=no_active_loan');
        exit;
    }
}

$workbenchRoles = ['Cataloger', 'System Manager'];
if (in_array($role, $workbenchRoles, true)) {
    $backUrl   = 'admin_dashboard.php';
    $backLabel = '&larr; Back to Workbench';
} elseif ($role === 'Librarian') {
    $backUrl   = 'index.php';
    $backLabel = '&larr; Back to Shelf';
} else {
    $backUrl   = 'my_loans.php';
    $backLabel = '&larr; Back to Shelf';
}

$streamUrl = 'stream_pdf.php?book_id=' . urlencode((string) $book['book_id']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reading: <?= htmlspecialchars($book['title']) ?> — The Reading Room</title>
    <link rel="stylesheet" href="assets/style.css?v=16">
    <script>
      (function() {
        const savedTheme = localStorage.getItem('rr_theme') || 'default';
        if (savedTheme !== 'default') {
          document.documentElement.setAttribute('data-theme', savedTheme);
        }
      })();
    </script>
</head>
<body class="reader-body">

    <header class="reader-header">
        <div class="reader-left">
            <a href="<?= htmlspecialchars($backUrl) ?>" class="btn-back"><?= $backLabel ?></a>
            <div class="book-meta">
                <div class="book-title">
                    [<?= htmlspecialchars($book['book_index']) ?>] <?= htmlspecialchars($book['title']) ?>
                </div>
                <div class="book-sub">
                    by <?= htmlspecialchars($book['author']) ?> &bull; <?= htmlspecialchars($book['genre_category']) ?>
                </div>
            </div>
        </div>

        <div class="reader-right">
            <?php if ($isStaff): ?>
                <span class="loan-badge"><?= htmlspecialchars($role) ?> Preview</span>
            <?php elseif ($loanInfo): ?>
                <span class="loan-badge">
                    Due: <?= htmlspecialchars(date('M d, Y', strtotime($loanInfo['due_date']))) ?>
                </span>
            <?php endif; ?>
            <a href="<?= htmlspecialchars($streamUrl) ?>" target="_blank" class="btn-raw">Open in New Tab</a>
        </div>
    </header>

    <main class="reader-viewport">
        <!-- #toolbar=1 enables built-in zoom, page jump, and search; navpanes=0 keeps sidebar clean -->
        <object 
            data="<?= htmlspecialchars($streamUrl) ?>#toolbar=1&navpanes=0&scrollbar=1" 
            type="application/pdf" 
            class="pdf-frame">
            <iframe 
                src="<?= htmlspecialchars($streamUrl) ?>#toolbar=1&navpanes=0" 
                class="pdf-frame" 
                title="<?= htmlspecialchars($book['title']) ?>">
                <div class="pdf-fallback">
                    <p>Your browser does not support inline PDF viewing.</p>
                    <a href="<?= htmlspecialchars($streamUrl) ?>" target="_blank">Open Digital Book (PDF)</a>
                </div>
            </iframe>
        </object>
    </main>

</body>
</html>