<?php
/** KashHub roles: business member assignments + system-wide permission editor. */
require_once __DIR__ . '/../assets/functions.php';
if (!isVerified() || empty($_SESSION['auth']->id)) { http_response_code(403); exit('Login required.'); }
$actorId = (int)$_SESSION['auth']->id;
$businessId = filter_input(INPUT_GET, 'business_id', FILTER_VALIDATE_INT);
$businessId = ($businessId !== false && $businessId !== null && $businessId > 0) ? $businessId : 0;

// Check global administration against system-scoped assignments, not business role names.
function krGlobalAdmin(int $userId): bool {
    $res = prepared_statements("SELECT ru.user_id FROM cashbook_role_user ru JOIN cashbook_roles r ON r.id=ru.role_id WHERE ru.user_id=? AND ru.business_id=0 AND LOWER(r.name) IN ('superadministrator','superadmin') LIMIT 1", 'i', [$userId]);
    if ($res && $res->num_rows) return true;
    // Migration support: existing legacy administrator designation.
    $res = prepared_statements("SELECT u.id FROM cashbook_users u JOIN cashbook_roles r ON r.id=u.role_id WHERE u.id=? AND LOWER(r.name) IN ('superadministrator','superadmin') LIMIT 1", 'i', [$userId]);
    return $res && $res->num_rows > 0;
}
function krBusinessOwner(int $userId, int $businessId): bool {
    $res = prepared_statements('SELECT id FROM cashbook_business_profile WHERE id=? AND user_id=? LIMIT 1', 'ii', [$businessId,$userId]);
    return $res && $res->num_rows > 0;
}
function krHtml($value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
function krFetch(string $sql, string $types='', array $args=[]): array {
    $result = prepared_statements($sql, $types, $args);
    return $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
}
$isAdmin = krGlobalAdmin($actorId);
if ($businessId === 0 && !$isAdmin) { http_response_code(403); exit('System administrator access required.'); }
if ($businessId > 0 && !$isAdmin && !krBusinessOwner($actorId,$businessId)) { http_response_code(403); exit('Only the business owner or system administrator can manage members.'); }
if (empty($_SESSION['kh_csrf'])) $_SESSION['kh_csrf'] = bin2hex(random_bytes(32));
$csrf = $_SESSION['kh_csrf'];
$roles = krFetch('SELECT id,name FROM cashbook_roles ORDER BY name');
$roles = array_values(array_filter($roles, function($role) use ($businessId) {
    $name = strtolower(trim($role['name']));
    return $businessId === 0 ? in_array($name,['superadministrator','superadmin'],true) : !in_array($name,['superadministrator','superadmin','owner'],true);
}));
$members = $businessId === 0 ? krFetch('SELECT id,name,email FROM cashbook_users ORDER BY name') : krFetch('SELECT id,name,email FROM cashbook_users WHERE business_id=? ORDER BY name','i',[$businessId]);
$assignments = krFetch('SELECT user_id,role_id FROM cashbook_role_user WHERE business_id=?','i',[$businessId]);
$assignedLookup=[];
foreach ($assignments as $item) $assignedLookup[(int)$item['user_id'].':'.(int)$item['role_id']] = true;
$legacyAdmins=[];
if ($businessId===0) foreach (krFetch("SELECT u.id FROM cashbook_users u JOIN cashbook_roles r ON r.id=u.role_id WHERE LOWER(r.name) IN ('superadministrator','superadmin')") as $row) $legacyAdmins[(int)$row['id']]=true;
$permissionRoles = $isAdmin ? krFetch('SELECT id,name FROM cashbook_roles ORDER BY name') : [];
$selectedRole = (int)($_GET['role_id'] ?? ($permissionRoles[0]['id'] ?? 0));
if ($isAdmin && $permissionRoles && !in_array($selectedRole,array_map(fn($r)=>(int)$r['id'],$permissionRoles),true)) $selectedRole=(int)$permissionRoles[0]['id'];
$permissions = $isAdmin ? krFetch('SELECT id,permission_key,module,description FROM cashbook_permissions ORDER BY module,permission_key') : [];
$selectedPermissions = $isAdmin && $selectedRole ? krFetch('SELECT permission_id FROM cashbook_role_permissions WHERE role_id=?','i',[$selectedRole]) : [];
$checked = array_fill_keys(array_map(fn($r)=>(int)$r['permission_id'],$selectedPermissions),true);
$permissionGroups = [];
foreach ($permissions as $permission) {
    $permissionGroups[$permission['module']][] = $permission;
}
pageHeader('Roles & Access');
?>
<div class="container-fluid py-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
        <div><h3 class="mb-1"><i class="fa fa-user-shield text-success mr-2"></i> Roles & Access</h3><p class="text-muted mb-0"><?= $businessId ? 'Assign roles to members of this business.' : 'Manage system administrator assignments and role permissions.' ?></p></div>
        <a class="btn btn-outline-secondary btn-flat" href="../"><i class="fa fa-arrow-left mr-1"></i> Back</a>
    </div>
    <?php if (isset($_GET['saved'])): ?><div class="alert alert-success">Changes saved. Affected users should sign in again to refresh access.</div><?php endif; ?>
    <div id="roleAlert" role="status" aria-live="polite"></div>
    <div class="card shadow-sm mb-4">
        <div class="card-header"><strong><i class="fa fa-users mr-1"></i> <?= $businessId ? 'Business Member Assignments' : 'System Administrator Assignments' ?></strong></div>
        <div class="card-body">
            <p class="text-muted small"><?= $businessId ? 'Owner status is determined by the business profile and cannot be assigned here.' : 'Superadministrator is system-wide. Existing legacy administrators are shown for migration.' ?></p>
            <div class="table-responsive"><table class="table table-bordered table-hover table-sm" style="min-width:650px">
                <thead class="thead-light"><tr><th>Member</th><?php foreach($roles as $role): ?><th class="text-center"><?=krHtml(ucwords(str_replace('_',' ',$role['name'])))?></th><?php endforeach; ?></tr></thead>
                <tbody><?php foreach($members as $member): ?><tr><td><strong><?=krHtml($member['name'])?></strong><small class="text-muted d-block"><?=krHtml($member['email'])?><?php if(isset($legacyAdmins[(int)$member['id']])): ?> · Legacy administrator<?php endif; ?></small></td>
                <?php foreach($roles as $role): $assigned=isset($assignedLookup[(int)$member['id'].':'.(int)$role['id']]); ?>
                    <td class="text-center"><button type="button" class="btn btn-sm btn-flat <?= $assigned?'btn-outline-danger':'btn-outline-success' ?> role-change" data-user="<?=(int)$member['id']?>" data-role="<?=(int)$role['id']?>" data-operation="<?=$assigned?'revoke':'assign'?>"><?= $assigned?'Revoke':'Assign' ?></button><?php if (!$assigned && isset($legacyAdmins[(int)$member['id']])): ?><small class="text-muted d-block">Legacy access active</small><?php endif; ?></td>
                <?php endforeach; ?></tr><?php endforeach; ?>
                <?php if(!$members): ?><tr><td colspan="<?=count($roles)+1?>" class="text-center text-muted p-4">No members found.</td></tr><?php endif; ?></tbody>
            </table></div>
        </div>
    </div>
    <?php if ($isAdmin): ?>
    <style>
        #role-permissions .kh-permission-toolbar { display: flex; align-items: end; flex-wrap: wrap; gap: .75rem; }
        #role-permissions .kh-permission-search { flex: 1 1 15rem; }
        #role-permissions .kh-permission-search[hidden] { display: none; }
        #role-permissions .kh-permission-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(min(100%, 16rem), 1fr));
            align-items: start;
            gap: .75rem;
        }
        #role-permissions .kh-permission-group { border: 1px solid #dce4e9; border-radius: .45rem; min-width: 0; }
        #role-permissions .kh-permission-module {
            background: #f4f8f5;
            border-bottom: 1px solid #dce4e9;
            border-radius: .45rem .45rem 0 0;
            display: flex;
            justify-content: space-between;
            align-items: baseline;
            gap: .75rem;
            padding: .6rem .75rem;
        }
        #role-permissions .kh-permission-option {
            display: flex;
            gap: .55rem;
            align-items: flex-start;
            padding: .55rem .75rem;
            margin: 0;
            cursor: pointer;
        }
        #role-permissions .kh-permission-option + .kh-permission-option { border-top: 1px solid #edf1f3; }
        #role-permissions .kh-permission-option:hover,
        #role-permissions .kh-permission-option:focus-within { background: #f4f8f5; }
        #role-permissions .kh-permission-option input { flex: none; margin-top: .23rem; }
        #role-permissions .kh-permission-key { display: block; overflow-wrap: anywhere; }
        #role-permissions .kh-permission-option[hidden],
        #role-permissions .kh-permission-group[hidden] { display: none; }
    </style>
    <section class="card shadow-sm mb-4" id="role-permissions" aria-labelledby="role-permissions-title">
        <div class="card-body">
            <h2 class="h5 mb-1" id="role-permissions-title">Role permissions</h2>
            <p class="small text-muted mb-3">Changes to a role apply to its assignments across all businesses.</p>

            <div class="kh-permission-toolbar mb-3">
                <form method="get" action="index.php#role-permissions">
                    <input type="hidden" name="business_id" value="<?=$businessId?>">
                    <label for="roleSelect" class="small mb-1">Role</label>
                    <select class="form-control form-control-sm" id="roleSelect" name="role_id" onchange="this.form.submit()">
                        <?php foreach ($permissionRoles as $role): ?>
                            <option value="<?=(int) $role['id']?>" <?= (int) $role['id'] === $selectedRole ? 'selected' : ''; ?>>
                                <?=krHtml(ucwords(str_replace('_', ' ', $role['name'])))?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <noscript><button type="submit" class="btn btn-sm btn-secondary mt-2">Load role</button></noscript>
                </form>
                <?php if ($permissions && $selectedRole): ?>
                    <div class="kh-permission-search" id="permission-filter" hidden>
                        <label for="permission-search" class="small mb-1">Find a permission</label>
                        <input class="form-control form-control-sm" type="search" id="permission-search" placeholder="Search by module, name or key">
                    </div>
                <?php endif; ?>
            </div>

            <?php if (!$permissions): ?>
                <div class="alert alert-warning mb-0">Permission definitions are missing. Initialize the RBAC tables before editing permissions.</div>
            <?php elseif ($selectedRole): ?>
                <form method="post" action="save_permissions.php" id="permission-editor">
                    <input type="hidden" name="csrf" value="<?=krHtml($csrf)?>">
                    <input type="hidden" name="action" value="permissions">
                    <input type="hidden" name="business_id" value="<?=$businessId?>">
                    <input type="hidden" name="role_id" value="<?=$selectedRole?>">
                    <div class="kh-permission-grid">
                        <?php foreach ($permissionGroups as $module => $group): ?>
                            <?php $enabled = count(array_filter($group, static fn ($item) => isset($checked[(int) $item['id']]))); ?>
                            <fieldset class="kh-permission-group" aria-label="<?=krHtml(strtoupper($module === 'sms' ? 'SMS' : $module));?>">
                                <div class="kh-permission-module">
                                    <h3 class="h6 mb-0" data-permission-module><?=krHtml($module === 'sms' ? 'SMS' : ucwords(str_replace('_', ' ', $module)));?></h3>
                                    <span class="small text-muted text-nowrap" data-permission-count><?=$enabled;?> / <?=count($group);?></span>
                                </div>
                                <?php foreach ($group as $permission): ?>
                                    <?php $permissionId = (int) $permission['id']; ?>
                                    <label class="kh-permission-option">
                                        <input type="checkbox" name="permission_ids[]" value="<?=$permissionId;?>" <?=isset($checked[$permissionId]) ? 'checked' : '';?>>
                                        <span>
                                            <strong class="small"><?=krHtml($permission['description']);?></strong>
                                            <small class="text-muted kh-permission-key"><?=krHtml($permission['permission_key']);?></small>
                                        </span>
                                    </label>
                                <?php endforeach; ?>
                            </fieldset>
                        <?php endforeach; ?>
                    </div>
                    <p id="permission-no-matches" class="text-muted py-3 mb-0" role="status" hidden>No permissions match your search.</p>
                    <div class="d-flex justify-content-between align-items-center flex-wrap border-top mt-3 pt-3">
                        <span class="small text-muted mr-2" id="permission-selection-count" aria-live="polite"><?=count(array_intersect_key(array_column($permissions, null, 'id'), $checked));?> permissions selected</span>
                        <button type="submit" class="btn btn-sm btn-success"><i class="fa fa-save mr-1" aria-hidden="true"></i> Save permissions</button>
                    </div>
                </form>
            <?php endif; ?>
        </div>
    </section>
    <?php endif; ?>
</div>
<script>
(() => {
    const editor = document.getElementById('permission-editor');
    if (editor) {
        const search = document.getElementById('permission-search');
        const groups = [...editor.querySelectorAll('.kh-permission-group')].map(group => ({
            group,
            moduleName: group.querySelector('[data-permission-module]').textContent.toLowerCase(),
            counter: group.querySelector('[data-permission-count]'),
            options: [...group.querySelectorAll('.kh-permission-option')]
        }));
        const selectionCount = document.getElementById('permission-selection-count');
        const noMatches = document.getElementById('permission-no-matches');
        document.getElementById('permission-filter').hidden = false;

        function updateCounts() {
            let selected = 0;
            groups.forEach(({counter, options}) => {
                const count = options.filter(option => option.querySelector('input').checked).length;
                counter.textContent = count + ' / ' + options.length;
                selected += count;
            });
            selectionCount.textContent = selected + ' permission' + (selected === 1 ? '' : 's') + ' selected';
        }
        search.addEventListener('input', () => {
            const query = search.value.toLowerCase().trim();
            let anyMatches = false;
            groups.forEach(({group, moduleName, options}) => {
                const moduleMatches = moduleName.includes(query);
                options.forEach(option => {
                    option.hidden = !moduleMatches && !option.textContent.toLowerCase().includes(query);
                });
                group.hidden = options.every(option => option.hidden);
                if (!group.hidden) anyMatches = true;
            });
            noMatches.hidden = anyMatches;
        });
        editor.addEventListener('change', updateCounts);
        updateCounts();
    }

    const alertBox=document.getElementById('roleAlert');
    document.querySelectorAll('.role-change').forEach(button => button.addEventListener('click',async () => {
        const operation=button.dataset.operation;
        if(!confirm(`${operation==='revoke'?'Revoke':'Assign'} this role for the selected member?`)) return;
        const payload=new URLSearchParams({action:'assignment',csrf:<?=json_encode($csrf)?>,business_id:<?=json_encode($businessId)?>,user_id:button.dataset.user,role_id:button.dataset.role,operation});
        button.disabled=true;
        try {
            const response=await fetch('save/index.php',{method:'POST',body:payload,credentials:'same-origin',headers:{'Accept':'application/json'}});
            const raw=await response.text();
            let result;
            try { result=JSON.parse(raw); }
            catch (_) {
                const pageTitle=(raw.match(/<title[^>]*>([^<]*)<\/title>/i)||[])[1];
                throw new Error(`Role endpoint returned HTML (HTTP ${response.status})${pageTitle ? ': '+pageTitle : ''}. Check that roles/save/index.php is deployed and inspect the server PHP error log.`);
            }
            if(!response.ok || !result.status) throw new Error(result.message || 'Unable to update role.');
            window.location.reload();
        } catch(error) { alertBox.className='alert alert-danger';alertBox.textContent=error.message;button.disabled=false; }
    }));
})();
</script>
<?php pageFooter(); ?>
