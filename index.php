<?php
require_once 'config/db.php';
require_once 'services/CatalogueService.php';

// Handle Logout action
if (isset($_GET['action']) && $_GET['action'] === 'logout') {
    session_destroy();
    header("Location: index.php");
    exit;
}

// Fetch all books to build curated 3-per-genre horizontal shelves
$books = searchBooks($pdo, '');

// Role & Borrowing Permissions (driven directly by SQL role in session)
$workbenchRoles     = ['Cataloger', 'System Manager'];
$staffRoles         = ['Librarian', 'Cataloger', 'System Manager'];
$canAccessWorkbench = isset($_SESSION['role']) && in_array($_SESSION['role'], $workbenchRoles, true);
$isStaff            = isset($_SESSION['role']) && in_array($_SESSION['role'], $staffRoles, true);
$isLibrarian        = isset($_SESSION['role']) && $_SESSION['role'] === 'Librarian';
$canBorrow          = isset($_SESSION['member_id']) && !$isStaff;

// Fetch logged-in regular member's wishlist book IDs & active borrowed book IDs
$wishlistedIds     = [];
$activeBorrowedIds = [];

if ($canBorrow) {
    $currentMemberId = (int)$_SESSION['member_id'];

    $wStmt = $pdo->prepare("SELECT book_id FROM wishlist WHERE member_id = :mid");
    $wStmt->execute([':mid' => $currentMemberId]);
    $wishlistedIds = array_map('intval', $wStmt->fetchAll(PDO::FETCH_COLUMN));

    $bStmt = $pdo->prepare("
        SELECT DISTINCT book_id 
        FROM borrowings 
        WHERE member_id = :mid 
          AND return_date IS NULL
          AND loan_status IN ('Pending', 'Issued')
    ");
    $bStmt->execute([':mid' => $currentMemberId]);
    $activeBorrowedIds = array_map('intval', $bStmt->fetchAll(PDO::FETCH_COLUMN));
}

// Group books by Genre (keep up to 3 books per genre for the landing page)
$booksByGenre = [];
foreach ($books as $b) {
    $gName = trim($b['genre_category'] ?? '');
    if ($gName === '') {
        $gName = 'General';
    }
    if (!isset($booksByGenre[$gName])) {
        $booksByGenre[$gName] = [
            'total' => 0,
            'items' => []
        ];
    }
    $booksByGenre[$gName]['total']++;
    if (count($booksByGenre[$gName]['items']) < 4) {
        $booksByGenre[$gName]['items'][] = $b;
    }
}
ksort($booksByGenre);
$totalCatalogCount = count($books);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>The Reading Room | Library Management System</title>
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
    </a>
    <div>
        <a href="index.php">Home</a>
        <a href="catalog.php">Full Inventory</a>
        <?php if ($canBorrow): ?>
            <a href="my_loans.php">My Loans</a>
        <?php endif; ?>
        <?php if ($canAccessWorkbench): ?>
            <a href="admin_dashboard.php" class="nav-staff-link">Staff Dashboard</a>
        <?php endif; ?>
        <?php if ($isLibrarian): ?>
            <a href="librarian_dashboard.php" class="nav-staff-link">Librarian Dashboard</a>
        <?php endif; ?>

        <?php if (isset($_SESSION['member_id'])): ?>
            <?php
                $navInitial  = strtoupper(mb_substr($_SESSION['full_name'] ?? 'U', 0, 1));
                $sessionPic  = $_SESSION['profile_pic'] ?? '';
                $hasValidPic = $sessionPic !== '' && (str_starts_with($sessionPic, 'http://') || str_starts_with($sessionPic, 'https://') || file_exists(__DIR__ . '/' . $sessionPic));
            ?>
            <a href="profile.php" class="nav-profile-pill" title="View & Edit Profile">
                <?php if ($hasValidPic): ?>
                    <img src="<?= htmlspecialchars($sessionPic) ?>" alt="Profile" class="nav-avatar">
                <?php else: ?>
                    <span class="nav-avatar-fallback"><?= htmlspecialchars($navInitial) ?></span>
                <?php endif; ?>
                <span><?= htmlspecialchars($_SESSION['full_name']) ?> (<?= htmlspecialchars($_SESSION['role'] ?? 'Member') ?>)</span>
            </a>
            <a href="index.php?action=logout">Logout</a>
        <?php else: ?>
            <a href="login.php">Log In</a>
            <a href="register.php" class="btn btn-signup">Sign Up</a>
        <?php endif; ?>
    </div>
</nav>

<section class="hero">
    <h1>Welcome to The Reading Room</h1>
    <p>Search the records, check book availability, and borrow books</p>
    
    <!-- Search submits directly to the full inventory page -->
    <form class="search-form" method="GET" action="catalog.php">
        <input type="text" 
               name="q" 
               placeholder="Search by Title, Author, ISBN, Genre, Publisher, or Book Index...">
        <button type="submit" class="btn">Search</button>
    </form>
</section>

<main class="container">

    <?php if (isset($_GET['payment']) && $_GET['payment'] === 'success' && !empty($_SESSION['last_payment_receipt'])):
        $rcpt = $_SESSION['last_payment_receipt'];
    ?>

    <div class="alert-banner alert-success pay-landing-banner">
        <span>
            <strong>Payment Successful!</strong> Your membership is active until
            <strong><?= htmlspecialchars($rcpt['valid_until']) ?></strong>
            (Ref: <code><?= htmlspecialchars($rcpt['receipt_ref']) ?></code>).
        </span>
        <a href="payment_gateway.php?download_receipt=1" class="btn btn-sm">
            &#8595; Download Receipt (PDF)
        </a>
    </div>
    <?php endif; ?>


    <div class="landing-section-header">
        <div>
            <span class="landing-eyebrow">CURATED COLLECTIONS</span>
            <h2 style="margin: 0;">Browse Shelves by Genre</h2>
        </div>
        <a href="catalog.php" class="btn">View All Books &rarr;</a>
    </div>

    <?php if (empty($booksByGenre)): ?>
        <p class="no-match-msg is-visible">No books are currently available in the library catalog.</p>
    <?php else: ?>
        <?php $aisleCounter = 1; ?>
        <?php foreach ($booksByGenre as $genreName => $genreData): ?>
            <section class="genre-shelf-block">
                <div class="genre-shelf-top">
                    <div>
                        <span class="landing-eyebrow">AISLE <?= str_pad((string)$aisleCounter++, 2, '0', STR_PAD_LEFT) ?></span>
                        <h3>
                            <?= htmlspecialchars($genreName) ?>
                        </h3>
                    </div>
                </div>

                <div class="horizontal-book-row">
                    <?php foreach ($genreData['items'] as $book): ?>
                        <?php
                            $bookId           = (int)$book['book_id'];
                            $rawGenre         = trim($book['genre_category'] ?? 'General');
                            $isBookAvailable  = ($book['available_copies'] > 0 && !empty($book['pdf_path']));
                            $inWishlist       = in_array($bookId, $wishlistedIds, true);
                            $isBorrowedByUser = in_array($bookId, $activeBorrowedIds, true);
                        ?>
                        <div class="book-card">
                            <div style="position: relative;">
                                <?php if ($canBorrow): ?>
                                    <form method="POST" action="wishlist_action.php" class="wishlist-heart-form">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="book_id" value="<?= $bookId ?>">
                                        <input type="hidden" name="redirect" value="index.php">
                                        <button type="submit" class="wishlist-heart-btn <?= $inWishlist ? 'is-saved' : '' ?>" title="<?= $inWishlist ? 'Remove from Wishlist' : 'Add to Wishlist' ?>">
                                            <?= $inWishlist ? '&#9829;' : '&#9825;' ?>
                                        </button>
                                    </form>
                                <?php endif; ?>

                                <img class="book-cover" 
                                     src="https://covers.openlibrary.org/b/isbn/<?= htmlspecialchars($book['isbn']) ?>-M.jpg" 
                                     alt="Book Cover">
                                
                                <span class="card-genre-chip"><?= htmlspecialchars($rawGenre) ?></span>
                                <h3><?= htmlspecialchars($book['title']) ?></h3>
                                <p class="book-author">by <?= htmlspecialchars($book['author']) ?></p>
                                <p class="book-publisher">
                                    <?= !empty($book['publication_year']) ? 'Published ' . (int)$book['publication_year'] : 'Library Edition' ?>
                                </p>   
                                <p class="book-meta-info">
                                    Index: <strong><?= htmlspecialchars($book['book_index']) ?></strong> &bull; ISBN: <?= htmlspecialchars($book['isbn']) ?>
                                </p>

                                <?php if ($isBookAvailable): ?>
                                    <?php if ($isStaff): ?>
                                        <span class="badge available">Available (<?= (int)$book['available_copies'] ?>/<?= (int)$book['total_copies'] ?>)</span>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="badge unavailable">Currently Unavailable</span>
                                <?php endif; ?>
                            </div>

                            <?php if ($isLibrarian): ?>
                                <?php if (!empty($book['pdf_path'])): ?>
                                    <div class="borrow-form">
                                        <a href="read_book.php?book_id=<?= $bookId ?>" class="btn btn-full-width">Read Book</a>
                                    </div>
                                <?php endif; ?>
                            <?php elseif ($canBorrow): ?>
                                <?php if ($isBorrowedByUser): ?>
                                    <div class="borrow-form">
                                        <button type="button" class="btn btn-full-width btn-borrowed" disabled>Borrowed</button>
                                    </div>
                                <?php elseif ($isBookAvailable): ?>
                                    <form method="POST" action="borrow_action.php" class="borrow-form">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="book_id" value="<?= $bookId ?>">
                                        <button type="submit" class="btn btn-full-width">Borrow Book</button>
                                    </form>
                                <?php endif; ?>
                            <?php elseif (!isset($_SESSION['member_id']) && $isBookAvailable): ?>
                                <a href="login.php" class="btn btn-login-borrow">Log in to Borrow</a>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                    <a href="catalog.php?genre=<?= urlencode(strtolower($genreName)) ?>" class="shelf-see-more-end" title="See more in <?= htmlspecialchars($genreName) ?>">
                        <span class="see-more-circle">&rsaquo;</span>
                        <span class="see-more-label">See More</span>
                    </a>
                </div>
            </section>
        <?php endforeach; ?>

        <!-- Main See More CTA Button -->
        <div class="see-all-cta-wrap">
            <a href="catalog.php" class="btn btn-see-all-main">
                Browse Complete Inventory
            </a>
        </div>
    <?php endif; ?>

    <!-- FAQs Section -->
    <section class="faq-section" id="faqs">
        <span class="landing-eyebrow">READER GUIDE &amp; HELP</span>
        <h2 style="margin: 0;">Frequently Asked Questions</h2>

        <div class="faq-grid">
            <details class="faq-item">
                <summary>How many books can I borrow at once?</summary>
                <p>Each active member can borrow up to 5 digital editions simultaneously. Once you return an active loan from your Loans page, your borrowing slot frees up immediately.</p>
            </details>

            <details class="faq-item">
                <summary>How do I read a book after borrowing it?</summary>
                <p>After clicking <strong>Borrow Book</strong>, open <strong>My Loans</strong> in the top navigation bar (or visit your Profile bookshelf) and click <strong>Read</strong> to launch the built-in PDF reader.</p>
            </details>

            <details class="faq-item">
                <summary>What happens if a book is currently unavailable?</summary>
                <p>If all copies are checked out, click the heart icon on the book card to save it to your <strong>Wishlist</strong> so you can quickly borrow it as soon as a copy is returned.</p>
            </details>

            <details class="faq-item">
                <summary>Can I change the reading theme of the website?</summary>
                <p>Yes. Visit your <strong>Profile</strong> page and choose between Ice Blue, Pure White, Parchment, and Dark Mode—your preference is saved automatically across pages.</p>
            </details>
        </div>
    </section>
</main>

<!-- Footer -->
<footer class="site-footer">
    <div class="footer-inner">
        <div>
            <div class="footer-brand">THE READING ROOM</div>
            <p class="footer-desc">
                A curated digital library and catalog management system built for seamless discovery, instant reading, and effortless collection tracking.
            </p>
        </div>

        <div class="footer-col">
            <h4>Explore</h4>
            <ul>
                <li><a href="index.php">Home</a></li>
                <li><a href="catalog.php">Complete Inventory</a></li>
                <li><a href="#faqs">FAQs</a></li>
            </ul>
        </div>

        <div class="footer-col">
            <h4>Account</h4>
            <ul>
                <?php if (isset($_SESSION['member_id'])): ?>
                    <li><a href="profile.php">My Profile</a></li>
                    <?php if ($canBorrow): ?>
                        <li><a href="my_loans.php">My Loans</a></li>
                    <?php endif; ?>
                    <?php if ($canAccessWorkbench): ?>
                        <li><a href="admin_dashboard.php">Staff Dashboard</a></li>
                    <?php endif; ?>
                    <?php if ($isLibrarian): ?>
                        <li><a href="librarian_dashboard.php">Librarian Dashboard</a></li>
                    <?php endif; ?>
                    <li><a href="index.php?action=logout">Logout</a></li>
                <?php else: ?>
                    <li><a href="login.php">Member Log In</a></li>
                    <li><a href="register.php">Create Membership</a></li>
                <?php endif; ?>
            </ul>
        </div>
    </div>

    <div class="footer-bottom">
        <span>&copy; <?= date('Y') ?> The Reading Room Library Management System. All rights reserved.</span>
        <span>Open to Every Mind</span>
    </div>
</footer>

</body>
</html>