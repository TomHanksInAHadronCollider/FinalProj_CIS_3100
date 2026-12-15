<?php
declare(strict_types=1);
require_once is_dir(__DIR__ . '/../shared') ? __DIR__ . '/../shared/bootstrap.php' : __DIR__ . '/../../shared/bootstrap.php';

$h = static fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>ListingLens · Smart Asset Platform</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/app.css" rel="stylesheet">
</head>
<body class="bg-body-tertiary">
<nav class="navbar navbar-expand bg-white border-bottom mb-4">
    <div class="container">
        <a class="navbar-brand fw-bold" href="index.php">Smart<span class="text-brand">Asset</span></a>
        <ul class="navbar-nav me-auto">
            <li class="nav-item"><a class="nav-link" href="index.php">Dashboard</a></li>
            <li class="nav-item"><a class="nav-link active" href="services.php">ListingLens services</a></li>
        </ul>
    </div>
</nav>

<main class="container pb-5">
    <section class="hero p-4 p-md-5 mb-5">
        <div class="kicker mb-2">ListingLens · built on the Smart Asset pipeline</div>
        <h1 class="display-6 fw-bold mb-3">From property photos and paperwork to a listing that's ready to publish.</h1>
        <p class="lead mb-0" style="max-width: 62ch">A real-estate service line for agents and brokerages. Upload listing photos, inspection reports and showing voice memos to get MLS-ready copy, photo QA, a risk-ranked disclosure digest and follow-up tasks, all searchable across every listing.</p>
    </section>

    <h2 class="h5 mb-3">Services</h2>
    <div class="row row-cols-1 row-cols-md-2 row-cols-xl-3 g-3 mb-5">
        <?php foreach (Catalog::SERVICES as $id => $svc): ?>
            <div class="col">
                <div class="card h-100">
                    <div class="card-body d-flex flex-column">
                        <div class="small text-secondary"><?= $h($svc['family']) ?></div>
                        <h3 class="h6 mt-1"><?= $h($svc['name']) ?></h3>
                        <p class="small text-secondary flex-grow-1"><?= $h($svc['tagline']) ?></p>
                        <div class="d-flex justify-content-between small">
                            <span class="text-secondary">Accepts: <?= $h(implode(', ', $svc['kinds'])) ?></span>
                            <strong>$<?= number_format($svc['unit_price_usd'], 2) ?> / asset</strong>
                        </div>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <h2 class="h5 mb-3">Plans</h2>
    <div class="row row-cols-1 row-cols-md-3 g-3 mb-2">
        <?php foreach (Catalog::PLANS as $i => $plan): ?>
            <div class="col">
                <div class="card h-100 <?= $i === 1 ? 'plan-featured' : '' ?>">
                    <div class="card-body d-flex flex-column">
                        <h3 class="h6"><?= $h($plan['name']) ?><?= $i === 1 ? ' <span class="badge text-bg-success ms-1">Most popular</span>' : '' ?></h3>
                        <div class="fs-2 fw-bold">$<?= (int) $plan['price_usd_month'] ?><small class="fs-6 text-secondary fw-normal"> / month</small></div>
                        <p class="small text-secondary flex-grow-1"><?= $h($plan['includes']) ?></p>
                        <a class="btn btn-brand" href="index.php">Try it on the dashboard</a>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
    <p class="small text-secondary mb-5">Prices are this project's commercialization model, not live billing. <code>stats.php</code> meters completed assets per service, which is the basis for usage-based billing.</p>

    <h2 class="h5 mb-3">Built-in safeguards</h2>
    <div class="row row-cols-1 row-cols-md-3 g-3">
        <div class="col"><div class="card h-100"><div class="card-body"><h3 class="h6">Fair Housing check</h3><p class="small text-secondary mb-0">Listing Copywriter describes the property, never the people, and returns a pass/fail check with notes on every result.</p></div></div></div>
        <div class="col"><div class="card h-100"><div class="card-body"><h3 class="h6">Privacy flags</h3><p class="small text-secondary mb-0">Photo QA flags faces, license plates, house numbers and personal documents before a photo goes public.</p></div></div></div>
        <div class="col"><div class="card h-100"><div class="card-body"><h3 class="h6">Not legal advice</h3><p class="small text-secondary mb-0">Disclosure Digest ranks issues by severity and refers every high-severity item to a licensed professional.</p></div></div></div>
    </div>
</main>
</body>
</html>
