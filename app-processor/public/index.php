<?php
declare(strict_types=1);
require_once is_dir(__DIR__ . '/../shared') ? __DIR__ . '/../shared/bootstrap.php' : __DIR__ . '/../../shared/bootstrap.php';

$h = static fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$families = [];
foreach (Catalog::SERVICES as $id => $svc) {
    $families[$svc['family']][$id] = $svc;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Smart Asset Platform</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/app.css" rel="stylesheet">
</head>
<body class="bg-body-tertiary">

<nav class="navbar navbar-expand bg-white border-bottom mb-4">
    <div class="container">
        <a class="navbar-brand fw-bold" href="index.php">Smart<span class="text-brand">Asset</span></a>
        <ul class="navbar-nav me-auto">
            <li class="nav-item"><a class="nav-link active" href="index.php">Dashboard</a></li>
            <li class="nav-item"><a class="nav-link" href="services.php">ListingLens services</a></li>
        </ul>
        <span class="navbar-text small font-monospace" id="modeLabel"></span>
    </div>
</nav>

<main class="container pb-5">
    <h1 class="h3 mb-1">Multimodal Smart Asset Manager</h1>
    <p class="text-secondary mb-4">Upload images, PDFs or audio. Files are stored and queued, then the AI worker processes them in the background. This page updates on its own every 3 seconds.</p>

    <!-- Status summary cards -->
    <div class="row g-2 mb-4" id="statusCards">
        <?php foreach (['PENDING' => 'Pending', 'PROCESSING' => 'Processing', 'COMPLETED' => 'Completed', 'FAILED' => 'Failed', 'REJECTED' => 'Rejected'] as $key => $label): ?>
            <div class="col">
                <div class="card h-100"><div class="card-body py-2">
                    <div class="fs-4 fw-semibold" data-count="<?= $h($key) ?>">0</div>
                    <div class="small text-secondary"><?= $h($label) ?></div>
                </div></div>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="row g-4">
        <div class="col-lg-4">
            <!-- Upload Form -->
            <div class="card mb-4">
                <div class="card-body">
                    <h2 class="h6 mb-3">Upload</h2>
                    <form id="uploadForm" enctype="multipart/form-data">
                        <label for="serviceSelect" class="form-label small fw-semibold">Service</label>
                        <select class="form-select mb-1" name="service" id="serviceSelect">
                            <?php foreach ($families as $family => $services): ?>
                                <optgroup label="<?= $h($family) ?>">
                                    <?php foreach ($services as $id => $svc): ?>
                                        <option value="<?= $h($id) ?>" data-tagline="<?= $h($svc['tagline']) ?>"><?= $h($svc['name']) ?> (<?= $h(implode(', ', $svc['kinds'])) ?>)</option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text mb-3" id="serviceHint"></div>

                        <div id="dropZone" class="drop-zone mb-2" tabindex="0" role="button" aria-label="Choose files to upload">
                            <strong>Drop files here</strong> or click to choose
                            <div class="small text-secondary mt-1"><?= $h(Media::summary()) ?>. Max <?= Config::maxUploadMb() ?> MB.</div>
                        </div>
                        <input type="file" name="asset" id="assetInput" class="d-none" multiple>
                    </form>
                    <div id="uploadAlert"></div>
                </div>
            </div>

            <!-- Cross-Modal Search -->
            <div class="card">
                <div class="card-body">
                    <h2 class="h6 mb-3">Semantic search</h2>
                    <form id="searchForm" enctype="multipart/form-data">
                        <div class="btn-group btn-group-sm w-100 mb-2" role="group" aria-label="Search mode">
                            <input type="radio" class="btn-check" name="mode" id="modeText" value="text" checked>
                            <label class="btn btn-outline-dark" for="modeText">Meaning (768-d)</label>
                            <input type="radio" class="btn-check" name="mode" id="modeMulti" value="multimodal">
                            <label class="btn btn-outline-dark" for="modeMulti">Looks like (1408-d)</label>
                        </div>
                        <div class="input-group mb-2">
                            <input type="text" name="q" id="searchQuery" class="form-control" placeholder="e.g. sunny kitchen with an island" maxlength="500">
                            <button type="submit" class="btn btn-dark">Search</button>
                        </div>
                        <div class="form-text mb-3">"Meaning" searches AI summaries, tags and transcripts. "Looks like" maps your words into image space to find matching photos.</div>
                        <label for="searchImage" class="form-label small fw-semibold">…or search with an image</label>
                        <input type="file" name="query_image" id="searchImage" accept="image/jpeg,image/png" class="form-control form-control-sm">
                        <div class="form-text">Finds visually and conceptually similar assets of every type.</div>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-lg-8">
            <div class="card">
                <div class="card-body">
                    <div class="d-flex align-items-center gap-2 mb-2">
                        <h2 class="h6 mb-0 me-auto" id="libraryTitle">Asset library</h2>
                        <button id="resetSearchBtn" class="btn btn-sm btn-outline-secondary d-none">Show all assets</button>
                        <select id="statusFilter" class="form-select form-select-sm w-auto" aria-label="Filter by status">
                            <option value="">All statuses</option>
                            <option>PENDING</option><option>PROCESSING</option><option>COMPLETED</option>
                            <option>FAILED</option><option>REJECTED</option>
                        </select>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead><tr><th>Asset</th><th>Service</th><th>Status</th><th class="text-nowrap">Uploaded</th></tr></thead>
                            <tbody id="assetTableBody"><tr><td colspan="4" class="text-center text-secondary py-4">Loading…</td></tr></tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</main>

<!-- Asset Detail Modal -->
<div class="modal fade" id="assetDetailModal" tabindex="-1" aria-labelledby="modalTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header gap-2">
                <h5 class="modal-title me-auto" id="modalTitle">Asset details</h5>
                <span id="modalStatus"></span>
                <button type="button" class="btn btn-sm btn-outline-primary d-none" id="modalRetry">Retry</button>
                <button type="button" class="btn btn-sm btn-outline-danger" id="modalDelete">Delete</button>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="row g-4">
                    <div class="col-md-4">
                        <div id="modalPreview" class="mb-3"></div>
                        <dl class="small mb-0" id="modalMeta"></dl>
                    </div>
                    <div class="col-md-8" id="modalBody"></div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="toast-container position-fixed bottom-0 end-0 p-3" id="toasts"></div>

<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/js/bootstrap.bundle.min.js"></script>
<script>window.SERVICES = <?= json_encode(Catalog::SERVICES, JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
<script src="assets/app.js"></script>
</body>
</html>
