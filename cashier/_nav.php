<?php
$activeCashierTab = $activeCashierTab ?? 'pos';
?>
<nav class="navbar navbar-expand-md bg-white border-bottom sn-cashier-navbar" aria-label="Cashier navigation">
    <div class="container">
        <a class="navbar-brand fw-semibold" href="index.php">Tansioco <span class="text-secondary">Cashier</span></a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#cashierNavigation" aria-controls="cashierNavigation" aria-expanded="false" aria-label="Toggle cashier navigation">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="cashierNavigation">
            <ul class="navbar-nav me-auto mb-2 mb-md-0">
                <li class="nav-item">
                    <a class="nav-link<?= $activeCashierTab === 'pos' ? ' active' : '' ?>" href="index.php"<?= $activeCashierTab === 'pos' ? ' aria-current="page"' : '' ?>>POS</a>
                </li>
                <li class="nav-item">
                    <a class="nav-link<?= $activeCashierTab === 'refunds' ? ' active' : '' ?>" href="refunds.php"<?= $activeCashierTab === 'refunds' ? ' aria-current="page"' : '' ?>>Refunds</a>
                </li>
            </ul>
            <div class="d-flex align-items-center gap-2 ms-auto sn-nav-account">
                <span class="text-secondary"><?= htmlspecialchars((string) ($_SESSION['username'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span>
                <form method="POST" action="index.php" class="m-0">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string) ($_SESSION['pos_csrf_token'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="logout">
                    <button type="submit" class="btn btn-outline-danger btn-sm">Log out</button>
                </form>
            </div>
        </div>
    </div>
</nav>
