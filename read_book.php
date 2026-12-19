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
          AND due_date > CURRENT_TIMESTAMP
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
    <link rel="stylesheet" href="assets/style.css?v=28">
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
<body class="reader-body" oncontextmenu="return false;">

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
        </div>
    </header>

    <!-- Custom Read-Only Toolbar (Editable Page Jump & Zoom Controls Only) -->
    <div class="ro-toolbar">
        <div class="ro-tool-group">
            <button type="button" id="ro-prev" class="ro-tool-btn" title="Previous Page">&lsaquo; Prev</button>
            <span class="ro-page-indicator">
                Page
                <input
                    type="number"
                    id="ro-page-input"
                    class="ro-page-input"
                    min="1"
                    value="1"
                    aria-label="Current page number"
                    title="Type a page number and press Enter"
                >
                of <strong id="ro-page-count">--</strong>
            </span>
            <button type="button" id="ro-next" class="ro-tool-btn" title="Next Page">Next &rsaquo;</button>
        </div>

        <div class="ro-tool-group">
            <button type="button" id="ro-zoom-out" class="ro-tool-btn" title="Zoom Out">&minus;</button>
            <span class="ro-zoom-label" id="ro-zoom-level">125%</span>
            <button type="button" id="ro-zoom-in" class="ro-tool-btn" title="Zoom In">+</button>
        </div>
    </div>

    <main class="reader-viewport ro-canvas-scroll" id="ro-viewport">
        <!-- Large Left & Right Circular Page Turn Buttons -->
        <button
            type="button"
            id="ro-side-prev"
            class="ro-side-nav ro-side-prev"
            title="Previous Page"
            aria-label="Previous Page"
        >&#8249;</button>

        <div id="ro-loading" class="ro-loading-msg">Loading book pages...</div>
        <canvas id="ro-pdf-canvas" class="ro-pdf-canvas"></canvas>

        <button
            type="button"
            id="ro-side-next"
            class="ro-side-nav ro-side-next"
            title="Next Page"
            aria-label="Next Page"
        >&#8250;</button>
    </main>

    <!-- PDF.js Library (Renders PDF pages onto Canvas without browser PDF toolbar) -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js"></script>
    <script>
      const pdfUrl = <?= json_encode($streamUrl, JSON_UNESCAPED_SLASHES) ?>;

      pdfjsLib.GlobalWorkerOptions.workerSrc =
        'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js';

      let pdfDoc         = null;
      let pageNum        = 1;
      let pageRendering  = false;
      let pageNumPending = null;
      let scale          = 1.25;

      const canvas      = document.getElementById('ro-pdf-canvas');
      const ctx         = canvas.getContext('2d');
      const viewportEl  = document.getElementById('ro-viewport');
      const loadingEl   = document.getElementById('ro-loading');
      const pageInputEl = document.getElementById('ro-page-input');
      const prevBtn     = document.getElementById('ro-prev');
      const nextBtn     = document.getElementById('ro-next');
      const sidePrevBtn = document.getElementById('ro-side-prev');
      const sideNextBtn = document.getElementById('ro-side-next');

      function updateNavControls(num) {
        const total = pdfDoc ? pdfDoc.numPages : 1;
        pageInputEl.value = num;

        const isFirst = (num <= 1);
        const isLast  = (num >= total);

        prevBtn.disabled     = isFirst;
        sidePrevBtn.disabled = isFirst;
        nextBtn.disabled     = isLast;
        sideNextBtn.disabled = isLast;
      }

      function renderPage(num) {
        pageRendering = true;
        pdfDoc.getPage(num).then(function(page) {
          const outputScale = window.devicePixelRatio || 1;
          const viewport    = page.getViewport({ scale: scale });

          canvas.width        = Math.floor(viewport.width * outputScale);
          canvas.height       = Math.floor(viewport.height * outputScale);
          canvas.style.width  = Math.floor(viewport.width) + 'px';
          canvas.style.height = Math.floor(viewport.height) + 'px';

          const transform = outputScale !== 1 ? [outputScale, 0, 0, outputScale, 0, 0] : null;

          const renderTask = page.render({
            canvasContext: ctx,
            transform: transform,
            viewport: viewport
          });

          renderTask.promise.then(function() {
            pageRendering = false;
            loadingEl.style.display = 'none';
            viewportEl.scrollTop = 0;

            if (pageNumPending !== null) {
              renderPage(pageNumPending);
              pageNumPending = null;
            }
          });
        });

        updateNavControls(num);
      }

      function queueRenderPage(num) {
        if (pageRendering) {
          pageNumPending = num;
        } else {
          renderPage(num);
        }
      }

      function goToPrevPage() {
        if (!pdfDoc || pageNum <= 1) return;
        pageNum--;
        queueRenderPage(pageNum);
      }

      function goToNextPage() {
        if (!pdfDoc || pageNum >= pdfDoc.numPages) return;
        pageNum++;
        queueRenderPage(pageNum);
      }

      function jumpToTypedPage() {
        if (!pdfDoc) return;
        let target = parseInt(pageInputEl.value, 10);
        if (isNaN(target) || target < 1) {
          target = 1;
        } else if (target > pdfDoc.numPages) {
          target = pdfDoc.numPages;
        }
        pageNum = target;
        queueRenderPage(pageNum);
      }

      prevBtn.addEventListener('click', goToPrevPage);
      sidePrevBtn.addEventListener('click', goToPrevPage);

      nextBtn.addEventListener('click', goToNextPage);
      sideNextBtn.addEventListener('click', goToNextPage);

      // Jump on Enter key or when leaving the page number input
      pageInputEl.addEventListener('keydown', function(e) {
        if (e.key === 'Enter') {
          e.preventDefault();
          jumpToTypedPage();
          pageInputEl.blur();
        }
      });

      pageInputEl.addEventListener('change', jumpToTypedPage);

      // Select all text on click for quick page typing
      pageInputEl.addEventListener('focus', function() {
        pageInputEl.select();
      });

      document.getElementById('ro-zoom-in').addEventListener('click', function() {
        if (scale >= 2.5) return;
        scale = Math.round((scale + 0.25) * 100) / 100;
        document.getElementById('ro-zoom-level').textContent = Math.round(scale * 100) + '%';
        queueRenderPage(pageNum);
      });

      document.getElementById('ro-zoom-out').addEventListener('click', function() {
        if (scale <= 0.75) return;
        scale = Math.round((scale - 0.25) * 100) / 100;
        document.getElementById('ro-zoom-level').textContent = Math.round(scale * 100) + '%';
        queueRenderPage(pageNum);
      });

      // Keyboard navigation + block Save (Ctrl+S), Print (Ctrl+P), and View Source (Ctrl+U)
      document.addEventListener('keydown', function(e) {
        if ((e.ctrlKey || e.metaKey) && ['s', 'p', 'u'].includes(e.key.toLowerCase())) {
          e.preventDefault();
          return false;
        }
        // Ignore arrow keys while typing in the page number box
        if (document.activeElement === pageInputEl) return;

        if (e.key === 'ArrowRight') {
          goToNextPage();
        } else if (e.key === 'ArrowLeft') {
          goToPrevPage();
        }
      });

      pdfjsLib.getDocument({
        url: pdfUrl,
        withCredentials: true
      }).promise.then(function(pdfDoc_) {
        pdfDoc = pdfDoc_;
        pageInputEl.max = pdfDoc.numPages;
        document.getElementById('ro-page-count').textContent = pdfDoc.numPages;
        renderPage(pageNum);
      }).catch(function() {
        loadingEl.textContent = 'Unable to load this digital edition right now. Please try again.';
      });
    </script>

</body>
</html>