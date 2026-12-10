<?php
require_once __DIR__ . '/../_session.php';
requireRole('admin');

require_once __DIR__ . '/../_conn.php';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$error = '';
$success = $_SESSION['user_management_success'] ?? '';
unset($_SESSION['user_management_success']);
$csrfToken = $_SESSION['csrf_token'];
$allowedRoles = ['admin', 'manager', 'cashier'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? '';
    $action = $_POST['action'] ?? '';

    if (!is_string($submittedToken) || !hash_equals($csrfToken, $submittedToken)) {
        $error = 'Your session has expired. Refresh the page and try again.';
    } elseif ($action === 'logout') {
        destroyAppSession();
        header('Location: ../login.php');
        exit;
    } elseif ($action === 'create') {
        $usernameInput = $_POST['username'] ?? null;
        $emailInput = $_POST['email'] ?? null;
        $passwordInput = $_POST['password'] ?? null;
        $roleInput = $_POST['role'] ?? null;
        $username = is_string($usernameInput) ? trim($usernameInput) : '';
        $email = is_string($emailInput) ? trim($emailInput) : '';
        $password = is_string($passwordInput) ? $passwordInput : '';
        $role = is_string($roleInput) ? $roleInput : '';

        if ($username === '' || $password === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || !in_array($role, $allowedRoles, true)) {
            $error = 'Enter a username, valid email, password, and valid role.';
        } elseif (emailAlreadyUsed($conn, $email)) {
            $error = 'That email address is already assigned to another user.';
        } else {
            $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $conn->prepare('INSERT INTO `users` (`username`, `email`, `password`, `role`) VALUES (?, ?, ?, ?)');
            $stmt->bind_param('ssss', $username, $email, $hashedPassword, $role);
            $stmt->execute();
            $stmt->close();

            $_SESSION['user_management_success'] = 'User created successfully.';
            header('Location: index.php');
            exit;
        }
    } elseif ($action === 'update') {
        $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
        $usernameInput = $_POST['username'] ?? null;
        $emailInput = $_POST['email'] ?? null;
        $passwordInput = $_POST['password'] ?? null;
        $roleInput = $_POST['role'] ?? null;
        $username = is_string($usernameInput) ? trim($usernameInput) : '';
        $email = is_string($emailInput) ? trim($emailInput) : '';
        $password = is_string($passwordInput) ? $passwordInput : '';
        $role = is_string($roleInput) ? $roleInput : '';

        if (!$id || $username === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || !in_array($role, $allowedRoles, true)) {
            $error = 'Enter a username, valid email, and valid role.';
        } elseif (emailAlreadyUsed($conn, $email, $id)) {
            $error = 'That email address is already assigned to another user.';
        } elseif ($password !== '') {
            $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $conn->prepare('UPDATE `users` SET `username` = ?, `email` = ?, `password` = ?, `role` = ? WHERE `id` = ?');
            $stmt->bind_param('ssssi', $username, $email, $hashedPassword, $role, $id);
            $stmt->execute();
            $stmt->close();

            $_SESSION['user_management_success'] = 'User updated successfully.';
            header('Location: index.php');
            exit;
        } else {
            $stmt = $conn->prepare('UPDATE `users` SET `username` = ?, `email` = ?, `role` = ? WHERE `id` = ?');
            $stmt->bind_param('sssi', $username, $email, $role, $id);
            $stmt->execute();
            $stmt->close();

            $_SESSION['user_management_success'] = 'User updated successfully.';
            header('Location: index.php');
            exit;
        }
    } elseif ($action === 'delete') {
        $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);

        if (!$id) {
            $error = 'Invalid user selected.';
        } else {
            $currentUsername = $_SESSION['username'] ?? '';
            $stmt = $conn->prepare('DELETE FROM `users` WHERE `id` = ? AND `username` <> ?');
            $stmt->bind_param('is', $id, $currentUsername);
            $stmt->execute();
            $deleted = $stmt->affected_rows;
            $stmt->close();

            if ($deleted === 0) {
                $error = 'User was not found or you cannot delete the account you are currently using.';
            } else {
                $_SESSION['user_management_success'] = 'User deleted successfully.';
                header('Location: index.php');
                exit;
            }
        }
    } else {
        $error = 'Invalid action.';
    }
}

$usersResult = $conn->query('SELECT `id`, `username`, `email`, `role`, `created_at` FROM `users` ORDER BY `id`');
$users = $usersResult->fetch_all(MYSQLI_ASSOC);
$currentUsername = is_string($_SESSION['username'] ?? null) ? $_SESSION['username'] : '';
$currentUserId = null;
foreach ($users as $listedUser) {
    if ($listedUser['username'] === $currentUsername) {
        $currentUserId = (int) $listedUser['id'];
        break;
    }
}

function escapeHtml(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function emailAlreadyUsed(mysqli $conn, string $email, ?int $excludeId = null): bool
{
    if ($excludeId === null) {
        $stmt = $conn->prepare('SELECT `id` FROM `users` WHERE `email` = ? LIMIT 1');
        $stmt->bind_param('s', $email);
    } else {
        $stmt = $conn->prepare('SELECT `id` FROM `users` WHERE `email` = ? AND `id` <> ? LIMIT 1');
        $stmt->bind_param('si', $email, $excludeId);
    }

    $stmt->execute();
    $stmt->store_result();
    $isUsed = $stmt->num_rows > 0;
    $stmt->close();
    return $isUsed;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="idle-csrf-token" content="<?= escapeHtml($_SESSION['idle_csrf_token']) ?>">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-sRIl4kxILFvY47J16cr9ZwB07vP4J8+LH7qKQnuqkuIAvNWLzeN8tE5YBujZqJLB" crossorigin="anonymous">
    <link rel="stylesheet" href="../styles.css">
    <script src="../_idle_timeout.js" defer></script>
    <title>Admin - User Management</title>
</head>
<body class="admin-users-page">
    <?php $navActive = 'users'; require __DIR__ . '/_nav.php'; ?>
    <main class="container py-5">
        <div class="d-flex flex-column flex-sm-row justify-content-between align-items-stretch align-items-sm-center gap-3 mb-4">
            <h1 class="h2 mb-0">User Management</h1>
             <button type="button" class="btn btn-success" data-bs-toggle="modal" data-bs-target="#addUserModal">
                Add New User
            </button>
        </div>

        <?php if ($error !== ''): ?>
            <div class="alert alert-danger" role="alert"><?= escapeHtml($error) ?></div>
        <?php endif; ?>
        <?php if ($success !== ''): ?>
            <div class="alert alert-success" role="alert"><?= escapeHtml($success) ?></div>
        <?php endif; ?>

        <div class="table-responsive d-none d-lg-block">
            <table class="table table-striped table-bordered align-middle">
                <thead class="table-dark">
                    <tr>
                        <th scope="col">ID</th>
                        <th scope="col">Username</th>
                        <th scope="col">Email</th>
                        <th scope="col">Password</th>
                        <th scope="col">Role</th>
                        <th scope="col">Created At</th>
                        <th scope="col">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($users === []): ?>
                        <tr>
                            <td colspan="7" class="text-center">No users found.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($users as $user): ?>
                            <?php $isCurrentUser = (int) $user['id'] === $currentUserId; ?>
                            <tr>
                                <td><?= (int) $user['id'] ?></td>
                                <td><?= escapeHtml($user['username']) ?></td>
                                <td><?= escapeHtml((string) $user['email']) ?></td>
                                <td>********</td>
                                <td><?= escapeHtml($user['role']) ?></td>
                                <td><?= escapeHtml($user['created_at']) ?></td>
                                <td>
                                    <button
                                        type="button"
                                        class="btn btn-warning btn-sm"
                                        data-bs-toggle="modal"
                                        data-bs-target="#editUserModal"
                                        data-user-id="<?= (int) $user['id'] ?>"
                                        data-username="<?= escapeHtml($user['username']) ?>"
                                        data-email="<?= escapeHtml((string) $user['email']) ?>"
                                        data-role="<?= escapeHtml($user['role']) ?>"
                                    >Edit</button>
                                    <?php if ($isCurrentUser): ?>
                                        <button type="button" class="btn btn-danger btn-sm" disabled aria-describedby="self-delete-note-<?= (int) $user['id'] ?>">Delete</button>
                                        <span id="self-delete-note-<?= (int) $user['id'] ?>" class="small text-secondary ms-1">Current account</span>
                                    <?php else: ?>
                                        <button
                                            type="button"
                                            class="btn btn-danger btn-sm"
                                            data-bs-toggle="modal"
                                            data-bs-target="#deleteUserModal"
                                            data-user-id="<?= (int) $user['id'] ?>"
                                            data-username="<?= escapeHtml($user['username']) ?>"
                                        >Delete</button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="admin-user-cards d-lg-none">
            <?php if ($users === []): ?>
                <div class="alert alert-secondary mb-0">No users found.</div>
            <?php else: ?>
                <?php foreach ($users as $user): ?>
                    <?php $isCurrentUser = (int) $user['id'] === $currentUserId; ?>
                    <article class="card admin-user-card">
                        <div class="card-body">
                            <div class="d-flex justify-content-between align-items-start gap-3 mb-3">
                                <div class="min-w-0">
                                    <h2 class="h5 text-break mb-1"><?= escapeHtml($user['username']) ?></h2>
                                    <span class="badge text-bg-light">User #<?= (int) $user['id'] ?></span>
                                </div>
                                <span class="badge sn-role-<?= escapeHtml($user['role']) ?>"><?= escapeHtml($user['role']) ?></span>
                            </div>
                            <dl class="admin-user-meta mb-3">
                                <dt>Email</dt>
                                <dd class="mb-2 text-break"><?= escapeHtml((string) $user['email']) ?></dd>
                                <dt>Created</dt>
                                <dd class="mb-0 text-break"><?= escapeHtml($user['created_at']) ?></dd>
                            </dl>
                            <div class="d-flex flex-wrap gap-2">
                                <button type="button" class="btn btn-warning btn-sm" data-bs-toggle="modal" data-bs-target="#editUserModal" data-user-id="<?= (int) $user['id'] ?>" data-username="<?= escapeHtml($user['username']) ?>" data-email="<?= escapeHtml((string) $user['email']) ?>" data-role="<?= escapeHtml($user['role']) ?>">Edit</button>
                                <?php if ($isCurrentUser): ?>
                                    <button type="button" class="btn btn-danger btn-sm" disabled aria-describedby="self-delete-card-note-<?= (int) $user['id'] ?>">Delete</button>
                                    <span id="self-delete-card-note-<?= (int) $user['id'] ?>" class="small text-secondary align-self-center">Current account</span>
                                <?php else: ?>
                                    <button type="button" class="btn btn-danger btn-sm" data-bs-toggle="modal" data-bs-target="#deleteUserModal" data-user-id="<?= (int) $user['id'] ?>" data-username="<?= escapeHtml($user['username']) ?>">Delete</button>
                                <?php endif; ?>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </main>

    <?php require __DIR__ . '/addUser.php'; ?>
    <?php require __DIR__ . '/editUser.php'; ?>
    <?php require __DIR__ . '/deleteUser.php'; ?>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/js/bootstrap.bundle.min.js" integrity="sha384-FKyoEForCGlyvwx9Hj09JcYn3nv7wiPVlz7YYwJrWVcXK/BmnVDxM+D2scQbITxI" crossorigin="anonymous"></script>
    <script>
        document.getElementById('editUserModal').addEventListener('show.bs.modal', function (event) {
            const button = event.relatedTarget;
            document.getElementById('edit-user-id').value = button.getAttribute('data-user-id');
            document.getElementById('edit-username').value = button.getAttribute('data-username');
            document.getElementById('edit-email').value = button.getAttribute('data-email');
            document.getElementById('edit-role').value = button.getAttribute('data-role');
            document.getElementById('edit-password').value = '';
        });
        document.getElementById('deleteUserModal').addEventListener('show.bs.modal', function (event) {
            const button = event.relatedTarget;
            document.getElementById('delete-user-id').value = button.getAttribute('data-user-id');
            document.getElementById('delete-user-name').textContent = button.getAttribute('data-username');
        });
    </script>
</body>
</html>
