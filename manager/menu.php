<?php
require_once __DIR__ . '/../_session.php';
requireRole('manager');

require_once __DIR__ . '/../_conn.php';

$menuAvailabilityColumn = $conn->query("SHOW COLUMNS FROM `menu_items` LIKE 'is_available'");
if ($menuAvailabilityColumn === false || $menuAvailabilityColumn->num_rows === 0) {
    $conn->query("ALTER TABLE `menu_items` ADD COLUMN `is_available` TINYINT(1) NOT NULL DEFAULT 1");
}

$riceAddonUpdate = $conn->prepare(
    "UPDATE `menu_items`
    SET `sub_category` = 'Add_Ons'
    WHERE LOWER(TRIM(`name`)) = 'rice'
        AND `category` = 'Main'
        AND (`sub_category` IS NULL OR `sub_category` <> 'Add_Ons')"
);
$riceAddonUpdate->execute();
$riceWasMoved = $riceAddonUpdate->affected_rows > 0;
$riceAddonUpdate->close();

if (empty($_SESSION['manager_csrf_token'])) {
    $_SESSION['manager_csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['manager_csrf_token'];
$error = '';
$success = $_SESSION['menu_management_success'] ?? '';
if ($riceWasMoved) {
    $success = 'Rice moved to the Add-ons subcategory.';
}
unset($_SESSION['menu_management_success']);

function managerMenuEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function managerMenuSubcategoryLabel(?string $subcategory): string
{
    if ($subcategory === null) {
        return '—';
    }

    return $subcategory === 'Add_Ons' ? 'Add-ons' : $subcategory;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? '';
    $action = $_POST['action'] ?? '';

    if (!is_string($submittedToken) || !hash_equals($csrfToken, $submittedToken)) {
        $error = 'Your session has expired. Refresh the page and try again.';
    } elseif ($action === 'update') {
        $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
        $nameInput = $_POST['name'] ?? null;
        $priceInput = $_POST['price'] ?? null;
        $availabilityInput = $_POST['is_available'] ?? null;
        $name = is_string($nameInput) ? trim($nameInput) : '';
        $price = is_string($priceInput) ? trim($priceInput) : '';
        $isAvailable = $availabilityInput === '1' ? 1 : ($availabilityInput === '0' ? 0 : null);

        if ($id === false || $id < 1 || !preg_match('/^.{1,100}$/us', $name) || !preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $price) || $isAvailable === null) {
            $error = 'Enter a valid item name, price, and availability.';
        } else {
            $stmt = $conn->prepare('UPDATE `menu_items` SET `name` = ?, `price` = ?, `is_available` = ? WHERE `id` = ?');
            $stmt->bind_param('ssii', $name, $price, $isAvailable, $id);
            $stmt->execute();
            $stmt->close();

            $_SESSION['menu_management_success'] = 'Menu item updated successfully.';
            header('Location: menu.php');
            exit;
        }
    } elseif ($action === 'delete') {
        $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);

        if ($id === false || $id < 1) {
            $error = 'Invalid menu item selected.';
        } else {
            $stmt = $conn->prepare('DELETE FROM `menu_items` WHERE `id` = ?');
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $deleted = $stmt->affected_rows;
            $stmt->close();

            if ($deleted === 0) {
                $error = 'Menu item was not found.';
            } else {
                $_SESSION['menu_management_success'] = 'Menu item deleted successfully.';
                header('Location: menu.php');
                exit;
            }
        }
    } else {
        $error = 'Invalid action.';
    }
}

$itemsResult = $conn->query('SELECT `id`, `name`, `price`, `category`, `sub_category`, `is_available` FROM `menu_items` ORDER BY `name`');
$items = $itemsResult->fetch_all(MYSQLI_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="idle-csrf-token" content="<?= managerMenuEscape($_SESSION['idle_csrf_token']) ?>">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-sRIl4kxILFvY47J16cr9ZwB07vP4J8+LH7qKQnuqkuIAvNWLzeN8tE5YBujZqJLB" crossorigin="anonymous">
    <link rel="stylesheet" href="../styles.css">
    <script src="../_idle_timeout.js" defer></script>
    <title>Manager | Menu Items</title>
</head>
<body class="manager-menu-page">
    <?php $navActive = 'menu'; require __DIR__ . '/_nav.php'; ?>
    <main class="container py-5">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <h1 class="h2 mb-0">Menu Items</h1>
        </div>

        <?php if ($error !== ''): ?>
            <div class="alert alert-danger" role="alert"><?= managerMenuEscape($error) ?></div>
        <?php endif; ?>
        <?php if ($success !== ''): ?>
            <div class="alert alert-success" role="alert"><?= managerMenuEscape($success) ?></div>
        <?php endif; ?>

        <?php if ($items !== []): ?>
            <div class="manager-menu-search mb-3" role="search">
                <label for="menu-item-search" class="form-label">Search menu items</label>
                <input type="search" id="menu-item-search" class="form-control" placeholder="Name, category, or availability" aria-controls="manager-menu-table manager-menu-cards">
            </div>
        <?php endif; ?>

        <div class="table-responsive d-none d-lg-block">
            <table class="table table-striped table-bordered align-middle" id="manager-menu-table">
                <thead class="table-dark">
                    <tr>
                        <th scope="col">Item Name</th>
                        <th scope="col">Category</th>
                        <th scope="col">Subcategory</th>
                        <th scope="col">Price (PHP)</th>
                        <th scope="col">Availability</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($items === []): ?>
                        <tr>
                            <td colspan="6" class="text-center">No menu items found.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($items as $item): ?>
                            <?php $availabilityLabel = (int) $item['is_available'] === 1 ? 'Available' : 'Unavailable'; ?>
                            <tr data-menu-search="<?= managerMenuEscape($item['name'] . ' ' . $item['category'] . ' ' . ($item['sub_category'] ?? '') . ' ' . $availabilityLabel) ?>">
                                <td><?= managerMenuEscape($item['name']) ?></td>
                                <td><?= managerMenuEscape($item['category']) ?></td>
                                <td><?= managerMenuEscape(managerMenuSubcategoryLabel($item['sub_category'])) ?></td>
                                <td>₱<?= managerMenuEscape(number_format((float) $item['price'], 2)) ?></td>
                                <td>
                                    <?php if ((int) $item['is_available'] === 1): ?>
                                        <span class="badge bg-success">Available</span>
                                    <?php else: ?>
                                        <span class="badge bg-secondary">Unavailable</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <button
                                        type="button"
                                        class="btn btn-warning btn-sm"
                                        data-bs-toggle="modal"
                                        data-bs-target="#editMenuItemModal"
                                        data-item-id="<?= (int) $item['id'] ?>"
                                        data-item-name="<?= managerMenuEscape($item['name']) ?>"
                                        data-item-price="<?= managerMenuEscape((string) $item['price']) ?>"
                                        data-item-availability="<?= (int) $item['is_available'] ?>"
                                    >Edit</button>
                                    <button
                                        type="button"
                                        class="btn btn-danger btn-sm"
                                        data-bs-toggle="modal"
                                        data-bs-target="#deleteMenuItemModal"
                                        data-item-id="<?= (int) $item['id'] ?>"
                                        data-item-name="<?= managerMenuEscape($item['name']) ?>"
                                    >Delete</button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="manager-menu-cards d-lg-none" id="manager-menu-cards">
            <?php if ($items === []): ?>
                <div class="alert alert-secondary mb-0">No menu items found.</div>
            <?php else: ?>
                <?php foreach ($items as $item): ?>
                    <?php $availabilityLabel = (int) $item['is_available'] === 1 ? 'Available' : 'Unavailable'; ?>
                    <article class="card manager-menu-card" data-menu-search="<?= managerMenuEscape($item['name'] . ' ' . $item['category'] . ' ' . ($item['sub_category'] ?? '') . ' ' . $availabilityLabel) ?>">
                        <div class="card-body">
                            <div class="d-flex justify-content-between align-items-start gap-3 mb-3">
                                <h2 class="h5 text-break mb-0"><?= managerMenuEscape($item['name']) ?></h2>
                                <?php if ((int) $item['is_available'] === 1): ?>
                                    <span class="badge bg-success">Available</span>
                                <?php else: ?>
                                    <span class="badge bg-secondary">Unavailable</span>
                                <?php endif; ?>
                            </div>
                            <dl class="manager-menu-meta mb-3">
                                <dt>Price</dt><dd>₱<?= managerMenuEscape(number_format((float) $item['price'], 2)) ?></dd>
                                <dt>Category</dt><dd class="text-break"><?= managerMenuEscape($item['category']) ?></dd>
                                <dt>Subcategory</dt><dd class="text-break"><?= managerMenuEscape(managerMenuSubcategoryLabel($item['sub_category'])) ?></dd>
                            </dl>
                            <div class="d-flex flex-wrap gap-2">
                                <button type="button" class="btn btn-warning btn-sm" data-bs-toggle="modal" data-bs-target="#editMenuItemModal" data-item-id="<?= (int) $item['id'] ?>" data-item-name="<?= managerMenuEscape($item['name']) ?>" data-item-price="<?= managerMenuEscape((string) $item['price']) ?>" data-item-availability="<?= (int) $item['is_available'] ?>">Edit</button>
                                <button type="button" class="btn btn-danger btn-sm" data-bs-toggle="modal" data-bs-target="#deleteMenuItemModal" data-item-id="<?= (int) $item['id'] ?>" data-item-name="<?= managerMenuEscape($item['name']) ?>">Delete</button>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <?php if ($items !== []): ?>
            <div id="menu-search-empty" class="alert alert-secondary d-none mt-3" role="status" aria-live="polite">No menu items match your search.</div>
        <?php endif; ?>
    </main>

    <div class="modal fade" id="editMenuItemModal" tabindex="-1" aria-labelledby="editMenuItemModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <form method="POST">
                    <div class="modal-header">
                        <h2 class="modal-title fs-5" id="editMenuItemModalLabel">Edit Menu Item</h2>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="csrf_token" value="<?= managerMenuEscape($csrfToken) ?>">
                        <input type="hidden" name="action" value="update">
                        <input type="hidden" name="id" id="edit-menu-item-id">
                        <div class="mb-3">
                            <label for="edit-menu-item-name" class="form-label">Item Name</label>
                            <input type="text" class="form-control" id="edit-menu-item-name" name="name" maxlength="100" required>
                        </div>
                        <div>
                            <label for="edit-menu-item-price" class="form-label">Price (PHP)</label>
                            <div class="input-group">
                                <span class="input-group-text">₱</span>
                                <input type="number" class="form-control" id="edit-menu-item-price" name="price" min="0" max="99999999.99" step="0.01" required>
                            </div>
                        </div>
                        <div class="mt-3">
                            <label for="edit-menu-item-availability" class="form-label">Availability</label>
                            <select class="form-select" id="edit-menu-item-availability" name="is_available" required>
                                <option value="1">Available</option>
                                <option value="0">Unavailable</option>
                            </select>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Save Changes</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="modal fade" id="deleteMenuItemModal" tabindex="-1" aria-labelledby="deleteMenuItemModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <form method="POST">
                    <div class="modal-header">
                        <h2 class="modal-title fs-5" id="deleteMenuItemModalLabel">Delete Menu Item</h2>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="csrf_token" value="<?= managerMenuEscape($csrfToken) ?>">
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" id="delete-menu-item-id">
                        <p class="mb-0">Are you sure you want to delete <strong id="delete-menu-item-name"></strong>?</p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-danger">Delete</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/js/bootstrap.bundle.min.js" integrity="sha384-FKyoEForCGlyvwx9Hj09JcYn3nv7wiPVlz7YYwJrWVcXK/BmnVDxM+D2scQbITxI" crossorigin="anonymous"></script>
    <script src="menu.js"></script>
</body>
</html>
