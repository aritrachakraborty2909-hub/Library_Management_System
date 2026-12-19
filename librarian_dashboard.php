<?php
// librarian_dashboard.php
// Librarian Circulation & Borrowing History Dashboard
require_once __DIR__ . '/config/db.php';

// 1. Verify Librarian (or System Manager) Authorization
$allowedRoles = ['Librarian', 'System Manager'];
if (!isset($_SESSION['member_id']) || !in_array($_SESSION['role'] ?? '', $allowedRoles, true)) {
    header('Location: login.php');
    exit;
}

// Forcefully auto-return any expired 14-day loans & restore book copy counts before loading ledger
if (function_exists('syncExpiredLoansAutoReturn')) {
    syncExpiredLoansAutoReturn($pdo);
} else {
    $pdo->beginTransaction();
    try {
        $pdo->exec("
            WITH expired_loans AS (
                UPDATE borrowings
                SET loan_status = 'Returned',
                    return_date = due_date::date
                WHERE loan_status = 'Issued'
                  AND return_date IS NULL
                  AND due_date::date < CURRENT_DATE
                RETURNING book_id
            ),
            copy_increments AS (
                SELECT book_id, COUNT(*)::int AS returned_count
                FROM expired_loans
                GROUP BY book_id
            )
            UPDATE books b
            SET available_copies = b.available_copies + ci.returned_count
            FROM copy_increments ci
            WHERE b.book_id = ci.book_id
        ");
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
}

$role             = $_SESSION['role'];
$searchQuery      = trim($_GET['q'] ?? '');
$statusFilter     = trim($_GET['status'] ?? 'all'); // all | Issued | Pending | Returned
$selectedMemberId = isset($_GET['member_id']) ? (int) $_GET['member_id'] : 0;
$selectedBookId   = isset($_GET['book_id']) ? (int) $_GET['book_id'] : 0;

// 2. Overall Circulation Metrics
$statsStmt = $pdo->query("
    SELECT
        COUNT(*) AS total_records,
        COUNT(*) FILTER (WHERE loan_status = 'Issued' AND return_date IS NULL) AS active_loans,
        COUNT(*) FILTER (WHERE loan_status = 'Returned' OR return_date IS NOT NULL) AS returned_loans,
        COUNT(*) FILTER (WHERE loan_status = 'Pending') AS pending_loans
    FROM borrowings
");
$stats = $statsStmt->fetch(PDO::FETCH_ASSOC);

// 3. Build Filtered Borrowing History Query
$sql = "
    SELECT
        br.borrowing_id,
        br.issue_date,
        br.due_date,
        br.return_date,
        br.loan_status,
        m.member_id,
        m.full_name AS member_name,
        m.email AS member_email,
        m.phone_number AS member_phone,
        b.book_id,
        b.book_index,
        b.title AS book_title,
        b.author AS book_author,
        b.isbn AS book_isbn,
        b.genre_category,
        b.available_copies,
        b.total_copies
    FROM borrowings br
    JOIN members m ON br.member_id = m.member_id
    JOIN books b ON br.book_id = b.book_id
    WHERE 1=1
";
$params = [];

if ($selectedMemberId > 0) {
    $sql .= " AND br.member_id = :selected_member_id";
    $params[':selected_member_id'] = $selectedMemberId;
}

if ($selectedBookId > 0) {
    $sql .= " AND br.book_id = :selected_book_id";
    $params[':selected_book_id'] = $selectedBookId;
}

if ($searchQuery !== '') {
    $words = preg_split('/\s+/', $searchQuery);
    foreach ($words as $idx => $word) {
        $key = ":w{$idx}";
        $sql .= " AND (
            m.full_name ILIKE {$key} OR
            m.email ILIKE {$key} OR
            COALESCE(m.phone_number, '') ILIKE {$key} OR
            CAST(m.member_id AS TEXT) = :exact{$idx} OR
            b.title ILIKE {$key} OR
            b.author ILIKE {$key} OR
            b.isbn ILIKE {$key} OR
            b.book_index ILIKE {$key} OR
            COALESCE(b.genre_category, '') ILIKE {$key}
        )";
        $params[$key] = '%' . $word . '%';
        $params[":exact{$idx}"] = $word;
    }
}

if ($statusFilter === 'Issued') {
    $sql .= " AND br.loan_status = 'Issued' AND br.return_date IS NULL";
} elseif ($statusFilter === 'Returned') {
    $sql .= " AND (br.loan_status = 'Returned' OR br.return_date IS NOT NULL)";
} elseif ($statusFilter === 'Pending') {
    $sql .= " AND br.loan_status = 'Pending'";
}

$sql .= "
    ORDER BY
        CASE
            WHEN br.loan_status = 'Issued' AND br.return_date IS NULL THEN 0
            WHEN br.loan_status = 'Pending' THEN 1
            ELSE 2
        END ASC,
        br.issue_date DESC,
        br.borrowing_id DESC
";

$historyStmt = $pdo->prepare($sql);
$historyStmt->execute($params);
$records = $historyStmt->fetchAll(PDO::FETCH_ASSOC);

// 4. Compute Member-level & Book-level Aggregated Summaries for the Filtered Results
$memberSummary = [];
$bookSummary   = [];

foreach ($records as $row) {
    $mid = (int) $row['member_id'];
    if (!isset($memberSummary[$mid])) {
        $memberSummary[$mid] = [
            'member_id' => $mid,
            'full_name' => $row['member_name'],
            'email'     => $row['member_email'],
            'total'     => 0,
            'active'    => 0,
            'returned'  => 0,
        ];
    }
    $memberSummary[$mid]['total']++;

    $bid = (int) $row['book_id'];
    if (!isset($bookSummary[$bid])) {
        $bookSummary[$bid] = [
            'book_id'          => $bid,
            'book_index'       => $row['book_index'],
            'title'            => $row['book_title'],
            'author'           => $row['book_author'],
            'available_copies' => (int) $row['available_copies'],
            'total_copies'     => (int) $row['total_copies'],
            'total_borrows'    => 0,
            'active_holders'   => [],
        ];
    }
    $bookSummary[$bid]['total_borrows']++;

    $isReturned = ($row['loan_status'] === 'Returned' || !empty($row['return_date']));
    $isActive   = ($row['loan_status'] === 'Issued' && empty($row['return_date']));

    if ($isReturned) {
        $memberSummary[$mid]['returned']++;
    } elseif ($isActive) {
        $memberSummary[$mid]['active']++;
        $bookSummary[$bid]['active_holders'][] = $row['member_name'];
    }
}

// Fetch quick-select dropdown lists for Members & Books
$allMembers = $pdo->query("SELECT member_id, full_name, email FROM members WHERE role = 'Member' ORDER BY full_name ASC")->fetchAll(PDO::FETCH_ASSOC);
$allBooks   = $pdo->query("SELECT book_id, book_index, title FROM books ORDER BY book_index ASC")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Librarian Dashboard — The Reading Room</title>
    <link rel="stylesheet" href="assets/style.css?v=18">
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
        <a href="index.php" class="brand" aria-label="The Reading Room Home">
            <img src="assets/logo.png" alt="The Reading Room" class="brand-logo">
            <span class="extra">Librarian Dashboard</span>
        </a>
        <div class="nav-links">
            <a href="index.php">Home</a>
            <a href="catalog.php">Full Inventory</a>
            <a href="librarian_dashboard.php" class="active">Librarian Dashboard</a>
            <a href="profile.php">Profile</a>
            <a href="index.php?action=logout">Logout</a>
        </div>
    </nav>

    <main class="container">

        <!-- KPI SUMMARY STRIP -->
        <section class="lib-kpi-grid">
            <div class="lib-kpi-card">
                <span class="lib-kpi-label">Total Borrowing Records</span>
                <strong class="lib-kpi-value"><?= (int) ($stats['total_records'] ?? 0) ?></strong>
            </div>
            <div class="lib-kpi-card lib-kpi-active">
                <span class="lib-kpi-label">Currently Active Loans</span>
                <strong class="lib-kpi-value"><?= (int) ($stats['active_loans'] ?? 0) ?></strong>
            </div>
            <div class="lib-kpi-card lib-kpi-returned">
                <span class="lib-kpi-label">Returned Books</span>
                <strong class="lib-kpi-value"><?= (int) ($stats['returned_loans'] ?? 0) ?></strong>
            </div>
        </section>

        <!-- SEARCH & FILTER PANEL -->
        <section class="card">
            <div class="catalog-header-bar">
                <div>
                    <span class="landing-eyebrow">CIRCULATION LEDGER</span>
                    <h2 class="catalog-heading">Search Member &amp; Book Borrowing History</h2>
                </div>
            </div>

            <form method="GET" action="librarian_dashboard.php" class="lib-filter-form">
                <div class="lib-filter-row">
                    <input
                        type="text"
                        name="q"
                        value="<?= htmlspecialchars($searchQuery) ?>"
                        placeholder="Search by Member Name, Email, Book Title, Author, ISBN, or Book Index..."
                        class="lib-search-input"
                    >

                    <select name="member_id" class="lib-select">
                        <option value="0">All Members</option>
                        <?php foreach ($allMembers as $m): ?>
                            <option value="<?= (int) $m['member_id'] ?>" <?= $selectedMemberId === (int) $m['member_id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($m['full_name']) ?> (<?= htmlspecialchars($m['email']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <select name="book_id" class="lib-select">
                        <option value="0">All Books</option>
                        <?php foreach ($allBooks as $b): ?>
                            <option value="<?= (int) $b['book_id'] ?>" <?= $selectedBookId === (int) $b['book_id'] ? 'selected' : '' ?>>
                                [<?= htmlspecialchars($b['book_index']) ?>] <?= htmlspecialchars($b['title']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <select name="status" class="lib-select">
                        <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>All Statuses</option>
                        <option value="Issued" <?= $statusFilter === 'Issued' ? 'selected' : '' ?>>Active (Issued)</option>
                        <option value="Returned" <?= $statusFilter === 'Returned' ? 'selected' : '' ?>>Returned</option>
                        <option value="Pending" <?= $statusFilter === 'Pending' ? 'selected' : '' ?>>Pending</option>
                    </select>

                    <button type="submit" class="btn btn-sm">Search</button>
                    <?php if ($searchQuery !== '' || $statusFilter !== 'all' || $selectedMemberId > 0 || $selectedBookId > 0): ?>
                        <a href="librarian_dashboard.php" class="btn btn-outline btn-sm">Reset</a>
                    <?php endif; ?>
                </div>
            </form>
        </section>

        <!-- CONTEXTUAL BREAKDOWN CARDS (Hidden when viewing a single Member's page) -->
        <?php if (($searchQuery !== '' || $selectedBookId > 0) && $selectedMemberId === 0 && !empty($records)): ?>
            <section class="lib-summary-split">
                <!-- Member Activity Breakdown -->
                <div class="card lib-summary-card">
                    <h3>Member Borrowing Breakdown (<?= count($memberSummary) ?>)</h3>
                    <div class="table-responsive">
                        <table>
                            <thead>
                                <tr>
                                    <th>Member</th>
                                    <th>Total</th>
                                    <th>Active</th>
                                    <th>Returned</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($memberSummary as $ms): ?>
                                    <tr>
                                        <td>
                                            <a href="librarian_dashboard.php?member_id=<?= $ms['member_id'] ?>" class="lib-entity-link">
                                                <strong><?= htmlspecialchars($ms['full_name']) ?></strong>
                                            </a><br>
                                            <span class="text-muted-sm"><?= htmlspecialchars($ms['email']) ?></span>
                                        </td>
                                        <td><strong><?= $ms['total'] ?></strong></td>
                                        <td><span class="lib-pill lib-pill-active"><?= $ms['active'] ?></span></td>
                                        <td><span class="lib-pill lib-pill-returned"><?= $ms['returned'] ?></span></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Book Circulation Breakdown -->
                <div class="card lib-summary-card">
                    <h3>Book Borrower Breakdown (<?= count($bookSummary) ?>)</h3>
                    <div class="table-responsive">
                        <table>
                            <thead>
                                <tr>
                                    <th>Book</th>
                                    <th>Copies</th>
                                    <th>Total Loans</th>
                                    <th>Currently Borrowed By</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($bookSummary as $bs): ?>
                                    <tr>
                                        <td>
                                            <a href="librarian_dashboard.php?book_id=<?= $bs['book_id'] ?>" class="lib-entity-link">
                                                <code><?= htmlspecialchars($bs['book_index']) ?></code>
                                                <strong><?= htmlspecialchars($bs['title']) ?></strong>
                                            </a><br>
                                            <span class="text-muted-sm"><?= htmlspecialchars($bs['author']) ?></span>
                                        </td>
                                        <td><?= $bs['available_copies'] ?> / <?= $bs['total_copies'] ?></td>
                                        <td><strong><?= $bs['total_borrows'] ?></strong></td>
                                        <td>
                                            <?php if (!empty($bs['active_holders'])): ?>
                                                <?php foreach ($bs['active_holders'] as $holder): ?>
                                                    <span class="lib-pill lib-pill-active"><?= htmlspecialchars($holder) ?></span>
                                                <?php endforeach; ?>
                                            <?php else: ?>
                                                <span class="text-muted-sm">None active</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>
        <?php endif; ?>

        <!-- COMPLETE BORROWING HISTORY LEDGER TABLE -->
        <section class="card">
            <div class="catalog-header-bar">
                <h2 class="catalog-heading">
                    Borrowing History Records (<?= count($records) ?>)
                </h2>
            </div>

            <?php if (empty($records)): ?>
                <p class="no-match-msg is-visible">No borrowing records match your current search or filter.</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table>
                        <thead>
                            <tr>
                                <th>Loan ID</th>
                                <th>Member Details</th>
                                <th>Book Details</th>
                                <th>Issue Date</th>
                                <th>Due Date</th>
                                <th>Return Date</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($records as $row): ?>
                                <?php
                                    $isReturned = ($row['loan_status'] === 'Returned' || !empty($row['return_date']));
                                    $isActive   = ($row['loan_status'] === 'Issued' && empty($row['return_date']));
                                ?>
                                <tr class="<?= $isActive ? 'lib-row-active' : '' ?>">
                                    <td><code>#<?= (int) $row['borrowing_id'] ?></code></td>
                                    <td>
                                        <a href="librarian_dashboard.php?member_id=<?= (int) $row['member_id'] ?>" class="lib-entity-link">
                                            <strong><?= htmlspecialchars($row['member_name']) ?></strong>
                                        </a><br>
                                        <span class="text-muted-sm">
                                            <?= htmlspecialchars($row['member_email']) ?>
                                            <?= !empty($row['member_phone']) ? ' &bull; ' . htmlspecialchars($row['member_phone']) : '' ?>
                                        </span>
                                    </td>
                                    <td>
                                        <a href="librarian_dashboard.php?book_id=<?= (int) $row['book_id'] ?>" class="lib-entity-link">
                                            <code><strong><?= htmlspecialchars($row['book_index']) ?></strong></code>
                                            <strong><?= htmlspecialchars($row['book_title']) ?></strong>
                                        </a><br>
                                        <span class="text-muted-sm">
                                            <?= htmlspecialchars($row['book_author']) ?> &bull; ISBN: <?= htmlspecialchars($row['book_isbn']) ?>
                                        </span>
                                    </td>
                                    <td><?= !empty($row['issue_date']) ? htmlspecialchars(date('M d, Y', strtotime($row['issue_date']))) : '—' ?></td>
                                    <td><?= !empty($row['due_date']) ? htmlspecialchars(date('M d, Y', strtotime($row['due_date']))) : '—' ?></td>
                                    <td>
                                        <?php if (!empty($row['return_date'])): ?>
                                            <?= htmlspecialchars(date('M d, Y', strtotime($row['return_date']))) ?>
                                        <?php else: ?>
                                            <span class="text-muted-sm">Not Returned</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($isReturned): ?>
                                            <span class="lib-pill lib-pill-returned">Returned</span>
                                        <?php elseif ($isActive): ?>
                                            <span class="lib-pill lib-pill-active">Active (Issued)</span>
                                        <?php else: ?>
                                            <span class="lib-pill lib-pill-pending"><?= htmlspecialchars($row['loan_status']) ?></span>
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