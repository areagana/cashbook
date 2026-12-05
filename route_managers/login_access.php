<?php

function khCanManageRouteManager(object $book): bool
{
    return empty($book->archived_at) && (khIsSuperAdmin() || khOwnsBusiness((int) $book->business_id));
}

function khRouteMemberToken(): string
{
    return $_SESSION['kh_route_member_csrf'] ??= bin2hex(random_bytes(32));
}

function khRouteMemberEscape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function khRouteManagerForm(object $book, ?array $manager): void
{
    $bookId = (int) $book->id;
    $memberId = (int) ($manager['login_user_id'] ?? 0);
    $members = prepared_statements(
        'SELECT id, name, email FROM cashbook_users WHERE business_id=? ORDER BY name, id',
        'i', [(int) $book->business_id]
    )->fetch_all(MYSQLI_ASSOC);
    $currentMember = null;
    foreach ($members as $member) {
        if ((int) $member['id'] === $memberId) $currentMember = $member;
    }
    ?>
    <form id="newRouteManagerForm" method="post">
        <input type="hidden" name="book_id" value="<?=$bookId;?>">
        <input type="hidden" name="route_manager_id" value="<?=(int) ($manager['id'] ?? 0);?>">
        <input type="hidden" name="form" value="newRouteManagerSave">
        <input type="hidden" name="action" value="SaveForm">
        <input type="hidden" name="route_member_csrf" value="<?=khRouteMemberEscape(khRouteMemberToken());?>">
        <?php foreach (['name'=>'Name', 'contact1'=>'Primary contact', 'contact2'=>'Other contact', 'nin'=>'NIN', 'residence'=>'Residence'] as $key=>$label): ?>
            <div class="form-group">
                <label for="kh-manager-<?=$key;?>"><?=$label;?></label>
                <input type="text" id="kh-manager-<?=$key;?>" name="<?=$key;?>" class="form-control"
                    maxlength="255" value="<?=khRouteMemberEscape($manager[$key] ?? '');?>" <?=$key === 'name' ? 'required' : '';?>>
            </div>
        <?php endforeach; ?>
        <fieldset class="border rounded p-3 mb-3">
            <legend class="h6 w-auto px-2">Book login</legend>
            <label for="kh-manager-login">Login account</label>
            <select id="kh-manager-login" name="manager_login" class="form-control mb-2">
                <?php if ($memberId): ?>
                    <option value="keep">Keep <?=khRouteMemberEscape($currentMember['email'] ?? ('login #' . $memberId));?></option>
                <?php endif; ?>
                <option value="none"><?=$memberId ? 'Unlink login from this manager' : 'Profile only';?></option>
                <option value="new">Create a Route Manager login</option>
                <optgroup label="Link an existing business member">
                    <?php foreach ($members as $member): ?>
                        <option value="<?=(int) $member['id'];?>">
                            <?=khRouteMemberEscape($member['name'] . ' (' . $member['email'] . ')');?>
                        </option>
                    <?php endforeach; ?>
                </optgroup>
            </select>
            <div id="kh-route-new-account" hidden>
                <div class="form-group">
                    <label for="kh-manager-email">Login email</label>
                    <input type="email" id="kh-manager-email" name="manager_email" class="form-control"
                        maxlength="255" autocomplete="off" disabled>
                </div>
                <div class="form-group">
                    <label for="kh-manager-password">Initial password</label>
                    <input type="password" id="kh-manager-password" name="manager_password" class="form-control"
                        minlength="12" maxlength="72" autocomplete="new-password" disabled>
                </div>
            </div>
            <small class="text-muted">Linked logins receive book membership and the Route Manager role. Unlinking removes this route link. Manage book membership and other roles separately.</small>
        </fieldset>
        <p class="text-danger mb-2" data-route-manager-error role="alert" hidden></p>
        <button type="submit" class="btn btn-primary">Save route manager</button>
    </form>
    <?php
}

function khRouteManagerSave(object $book, int $actor): void
{
    global $server;
    $token = $_POST['route_member_csrf'] ?? null;
    if (!is_string($token) || !hash_equals(khRouteMemberToken(), $token)) {
        throw new DomainException('Refresh the route manager form and try again.');
    }
    $bookId = (int) $book->id;
    $businessId = (int) $book->business_id;
    $id = filter_var($_POST['route_manager_id'] ?? '0', FILTER_VALIDATE_INT);
    $mode = $_POST['manager_login'] ?? 'none';
    if ($id === false || $id < 0 || !is_string($mode)) throw new DomainException('Invalid route manager details.');

    $details = [];
    foreach (['name', 'nin', 'contact1', 'contact2', 'residence'] as $key) {
        $value = $_POST[$key] ?? '';
        if (!is_string($value) || mb_strlen(trim($value)) > 255) throw new DomainException('Check the manager contact details.');
        $details[$key] = trim($value);
    }
    if ($details['name'] === '') throw new DomainException('Enter the manager name.');

    if (!$server->begin_transaction()) throw new RuntimeException('Unable to start route manager save.');
    try {
        $lockedBook = prepared_statements(
            'SELECT id FROM cashbook_books WHERE id=? AND business_id=? AND archived_at IS NULL FOR UPDATE',
            'ii', [$bookId, $businessId]
        )->fetch_assoc();
        if (!$lockedBook) throw new DomainException('This book is unavailable.');

        $existing = $id ? prepared_statements(
            'SELECT id, login_user_id FROM cashbook_route_managers WHERE id=? AND book_id=? FOR UPDATE',
            'ii', [$id, $bookId]
        )->fetch_assoc() : null;
        if ($id && !$existing) throw new DomainException('Route manager not found in this book.');
        $oldLogin = (int) ($existing['login_user_id'] ?? 0);
        $login = $oldLogin ?: null;
        if ($mode === 'none') {
            $login = null;
        } elseif ($mode !== 'keep') {
            $role = prepared_statements("SELECT id FROM cashbook_roles WHERE name='route_manager' ORDER BY id LIMIT 1")->fetch_assoc();
            if (!$role) throw new DomainException('Run the KashHub database migration to install the Route Manager role.');
            $roleId = (int) $role['id'];

            if ($mode === 'new') {
                $email = $_POST['manager_email'] ?? '';
                $password = $_POST['manager_password'] ?? '';
                if (!is_string($email) || strlen(trim($email)) > 255 || !filter_var(trim($email), FILTER_VALIDATE_EMAIL)) {
                    throw new DomainException('Enter a valid login email.');
                }
                if (!is_string($password) || strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0")) {
                    throw new DomainException('Enter an initial password of 12 to 72 bytes.');
                }
                $email = strtolower(trim($email));
                if (prepared_statements('SELECT id FROM cashbook_users WHERE email=? LIMIT 1 FOR UPDATE', 's', [$email])->fetch_assoc()) {
                    throw new DomainException('This email is already registered. Link the existing business member instead.');
                }
                $login = prepared_statements(
                    'INSERT INTO cashbook_users (name,email,contact,business_id,password,role_id) VALUES (?,?,?,?,?,?)',
                    'sssisi', [$details['name'], $email, $details['contact1'], $businessId, password_hash($password, PASSWORD_DEFAULT), $roleId]
                );
            } else {
                $login = filter_var($mode, FILTER_VALIDATE_INT);
                if (!$login || !prepared_statements(
                    'SELECT id FROM cashbook_users WHERE id=? AND business_id=? FOR UPDATE',
                    'ii', [$login, $businessId]
                )->fetch_assoc()) {
                    throw new DomainException('Select an existing member of this business.');
                }
            }

            if (!prepared_statements('SELECT id FROM cashbook_book_users WHERE book_id=? AND user_id=? LIMIT 1',
                'ii', [$bookId, $login])->fetch_assoc()) {
                prepared_statements('INSERT INTO cashbook_book_users (book_id,user_id) VALUES (?,?)', 'ii', [$bookId, $login]);
            }
            if (!prepared_statements('SELECT id FROM cashbook_role_user WHERE user_id=? AND role_id=? AND business_id=? LIMIT 1',
                'iii', [$login, $roleId, $businessId])->fetch_assoc()) {
                prepared_statements('INSERT INTO cashbook_role_user (user_id,role_id,business_id,assigned_by) VALUES (?,?,?,?)',
                    'iiii', [$login, $roleId, $businessId, $actor]);
            }
        }
        if ($id) {
            prepared_statements(
                'UPDATE cashbook_route_managers SET name=?,nin=?,contact1=?,contact2=?,residence=?,login_user_id=?,user_id=?
                 WHERE id=? AND book_id=?',
                'sssssiiii', [...array_values($details), $login, $actor, $id, $bookId]
            );
            if ($oldLogin || $login) {
                prepared_statements('UPDATE cashbook_routes SET sales_user_id=NULL WHERE book_id=? AND managers=? AND sales_user_id IS NOT NULL',
                    'ii', [$bookId, $id]);
            }
        } else {
            prepared_statements(
                'INSERT INTO cashbook_route_managers (name,nin,contact1,contact2,residence,login_user_id,user_id,book_id) VALUES (?,?,?,?,?,?,?,?)',
                'sssssiii', [...array_values($details), $login, $actor, $bookId]
            );
        }
        if (!$server->commit()) throw new RuntimeException('Unable to commit route manager changes.');
    } catch (Throwable $error) {
        $server->rollback();
        throw $error;
    }
}
