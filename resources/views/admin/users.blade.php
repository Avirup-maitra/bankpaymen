<x-app-layout><div class="payment-overview reconciliation-workspace">
<div class="overview-heading"><div><p class="eyebrow">ACCESS ADMINISTRATION</p><h1>Users & access rights</h1><p class="muted">Roles and reusable default profiles control menus, landing page, data scope, and actions on the next request.</p></div><div class="template-links">@if(auth()->user()?->isAdmin())<a class="button secondary" href="{{ route('admin.audit-logs') }}">Audit logs</a>@endif @can('config.view')<a class="button secondary" href="{{ route('admin.ops-health') }}">Ops health</a>@endcan</div></div>
@include('operations.messages')
<div class="notice">Denying a menu also disables its actions. Global exports require all-users data access. Rights administration requires the ADMIN role. Profile and sign-out remain available to every active user.</div>
@php($pwdConfirmedAt = (int) session('auth.password_confirmed_at', 0))
@php($pwdTimeout = (int) config('auth.password_timeout', 900))
@if(time() - $pwdConfirmedAt > $pwdTimeout)
    <div class="notice" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-top:8px;">
        <span>Sensitive actions (rights edits, profiles, bulk user import, 2FA reset, delete user) require recent password confirmation (valid {{ intdiv($pwdTimeout, 60) }} min).</span>
        <a class="button secondary" href="{{ route('password.confirm', ['next' => route('admin.users', [], false)]) }}">Confirm password now</a>
    </div>
@endif

@if(auth()->user()->hasAccess('users.permissions'))
<section class="report-panel">
    <div class="panel-heading"><div><h2>Default user settings · Access profiles</h2><p class="muted">Create reusable templates defining which sidebar menus, landing page, theme, and data scope new users get by default.</p></div><span class="status-badge">{{ $profiles->count() }} profile(s)</span></div>
    @forelse($profiles as $profile)
        @php($profileMenus = $profile->visibleMenus())
        <details class="report-panel" style="margin-bottom:12px;">
            <summary><strong>{{ $profile->name }}</strong>@if($profile->is_default) <span class="status-badge status-paid">Default for new users</span>@endif · {{ $profile->base_role }} · {{ $profile->allowsPermission('data.all') ? 'All payment data' : 'Own data only' }} · Landing: {{ $profile->landing_route ? ($landingOptions[$profile->landing_route] ?? $profile->landing_route) : 'First allowed menu' }} · {{ $profile->users_count }} user(s)</summary>
            <p class="muted" style="margin:10px 0;">Visible menus: @forelse($profileMenus as $m)<span class="status-badge" style="margin-right:4px;">{{ $m[0] }} {{ $m[1] }}</span>@empty<span>Profile only</span>@endforelse</p>
            @include('admin.profile-form', ['profile' => $profile, 'action' => route('admin.profiles.update', $profile), 'method' => 'PUT', 'submitLabel' => 'Save profile'])
            <form action="{{ route('admin.profiles.destroy', $profile) }}" method="POST" style="margin-top:12px;" onsubmit="return confirm('Delete this default profile? Existing users keep their current permissions.');">@csrf @method('DELETE')<button type="submit" class="button secondary">Delete profile</button></form>
        </details>
    @empty
        <p class="notice">No custom default profiles yet. New users currently inherit the built-in VIEWER/UPLOADER/ADMIN defaults. Create one below to define your standard menus and landing page.</p>
    @endforelse
    <details class="rights-editor" @if($profiles->isEmpty()) open @endif>
        <summary>Create default profile</summary>
        @include('admin.profile-form', ['profile' => null, 'action' => route('admin.profiles.store'), 'method' => 'POST', 'submitLabel' => 'Create default profile'])
    </details>
</section>
@endif

@can('users.create')
@if(session('bulk_user_import_result'))
    @php($importRes = session('bulk_user_import_result'))
    <section class="report-panel" style="border-color:#248a73;">
        <div class="panel-heading"><div><h2>Bulk user import summary</h2><p class="muted">{{ $importRes['created'] }} user(s) created with <strong>{{ $importRes['profile_name'] }}</strong> · {{ $importRes['skipped'] }} skipped.</p></div></div>
        @if(!empty($importRes['credential_token']))
            <div class="notice" style="margin:10px 0;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
                <span><strong>{{ $importRes['credential_count'] }} unique temporary password(s) generated.</strong> This encrypted download works <strong>once</strong> and expires in 3 minutes.</span>
                <a class="button primary" href="{{ route('admin.users.bulk-credentials', $importRes['credential_token']) }}">Download one-time credentials CSV ↓</a>
            </div>
        @endif
        @if(!empty($importRes['skipped_rows']))
            <div class="table-scroll"><table class="enterprise-table"><thead><tr><th>Row</th><th>Employee No</th><th>Reason skipped</th></tr></thead><tbody>
            @foreach(array_slice($importRes['skipped_rows'], 0, 100) as $skip)
                <tr><td>{{ $skip['row'] }}</td><td class="account-number">{{ $skip['employee_no'] ?: '—' }}</td><td>{{ $skip['reason'] }}</td></tr>
            @endforeach
            </tbody></table></div>
            @if(count($importRes['skipped_rows']) > 100)<p class="muted">Showing first 100 of {{ count($importRes['skipped_rows']) }} skipped rows.</p>@endif
        @endif
    </section>
@endif

<details class="report-panel" @if($errors->has('file') || $errors->has('default_password') || $errors->has('access_profile_id') || $errors->has('generate_unique_passwords') || $errors->has('must_change_password')) open @endif>
    <summary><strong>Bulk upload users (Employee No + Default password)</strong></summary>
    @if(time() - $pwdConfirmedAt > $pwdTimeout)
        <div class="notice" style="margin:10px 0;border-left:4px solid #d97706;background:#fffbeb;color:#78350f;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
            <span><strong>Step 1 required:</strong> Confirm your password before uploading so your file isn't lost.</span>
            <a class="button primary" href="{{ route('password.confirm', ['next' => route('admin.users', [], false)]) }}">Confirm password now</a>
        </div>
    @endif
    <p class="muted" style="margin:10px 0;">Upload a <strong>CSV, XLSX, or XLS</strong> list with column <code>employee_no</code> (required; also accepts <code>emp_no</code>, <code>emp_code</code>, <code>emp_id</code>) and optional columns <code>name</code>, <code>email</code>, <code>password</code>. Rows without a password use the default password below. Format <code>employee_no</code> as Text in Excel to preserve leading zeros. Users log in with their employee number (or email), password, and captcha. Duplicate employee numbers/emails are skipped safely.</p>
    <div style="margin-bottom:12px;"><a class="text-link" href="{{ route('admin.users.bulk-template') }}">Download sample CSV template ↓</a></div>
    <form method="POST" action="{{ route('admin.users.bulk-import') }}" enctype="multipart/form-data">
        @csrf
        <div class="transaction-filter-grid">
            <label>User list file (CSV / XLSX / XLS)<input type="file" name="file" accept=".csv,.txt,.xlsx,.xls" required></label>
            <label>Default password (optional if auto-generating unique passwords)<input type="password" name="default_password" id="bulk-default-password" minlength="10" maxlength="255" autocomplete="new-password" placeholder="Min 10 chars: A-Z, a-z, 0-9 &amp; symbol"></label>
            <label>Default access profile<select name="access_profile_id">@foreach($profiles as $profile)<option value="{{ $profile->id }}" @selected($profile->is_default)>{{ $profile->name }}{{ $profile->is_default ? ' (Default)' : '' }}</option>@endforeach @if($profiles->isEmpty())<option value="">VIEWER role default</option>@endif</select></label>
        </div>
        <div style="display:flex;flex-direction:column;gap:8px;margin-top:12px;">
            <label style="display:inline-flex;align-items:center;gap:8px;">
                <input type="checkbox" name="generate_unique_passwords" id="bulk-gen-unique-pw" value="1">
                <span><strong>Recommended:</strong> Generate a unique random temporary password for each user (one-time CSV download)</span>
            </label>
            <label style="display:inline-flex;align-items:center;gap:8px;">
                <input type="checkbox" name="must_change_password" value="1" checked>
                <span>Require password change on first login</span>
            </label>
        </div>
        <div style="margin-top:12px;"><button type="submit" class="button primary">Upload &amp; create users</button></div>
    </form>
</details>

<details class="report-panel"><summary>Create single user</summary><form method="POST" action="{{ route('admin.users.store') }}">@csrf<div class="transaction-filter-grid"><label>Name<input name="name" required maxlength="255"></label><label>Employee No (optional)<input name="employee_no" maxlength="50" placeholder="e.g. 001234 or EMP001"></label><label>Email (optional if Employee No given)<input type="email" name="email" maxlength="255"></label><label>Initial password<input type="password" name="password" required minlength="10" autocomplete="new-password" placeholder="Min 10 chars: A-Z, a-z, 0-9 &amp; symbol"></label>
<label>Default profile<select name="access_profile_id" id="create-user-profile"><option value="">Use role preset only</option>@foreach($profiles as $profile)<option value="{{ $profile->id }}" data-role="{{ $profile->base_role }}" data-landing="{{ $profile->landing_route ?? '' }}" @selected($profile->is_default)>{{ $profile->name }}{{ $profile->is_default ? ' (Default)' : '' }}</option>@endforeach</select></label>
<label>Role preset<select name="role" id="create-user-role">@foreach($roles as $role)<option @selected($role==='VIEWER')>{{ $role }}</option>@endforeach</select></label>
<label>Landing page (optional)<select name="landing_route" id="create-user-landing"><option value="">Use profile / first allowed menu</option>@foreach($landingOptions as $routeKey => $routeLabel)<option value="{{ $routeKey }}">{{ $routeLabel }}</option>@endforeach</select></label></div>
<label style="display:inline-flex;align-items:center;gap:8px;margin:12px 0;">
    <input type="checkbox" name="must_change_password" value="1">
    <span>Require password change on first login</span>
</label>
<div><button type="submit" class="button primary">Create user</button></div></form></details>
<script>
(() => {
    const profileSel = document.getElementById('create-user-profile');
    const roleSel = document.getElementById('create-user-role');
    const landingSel = document.getElementById('create-user-landing');
    if (!profileSel || !roleSel || !landingSel) return;
    const sync = () => {
        const opt = profileSel.selectedOptions[0];
        if (opt && opt.value) {
            roleSel.value = opt.dataset.role || 'VIEWER';
            landingSel.value = opt.dataset.landing || '';
        }
    };
    profileSel.addEventListener('change', sync);
    roleSel.addEventListener('change', () => {
        if (profileSel.selectedOptions[0]?.value && roleSel.value !== profileSel.selectedOptions[0].dataset.role) {
            profileSel.value = '';
            landingSel.value = '';
        }
    });
    sync();
})();
(() => {
    const genCb = document.getElementById('bulk-gen-unique-pw');
    const defPw = document.getElementById('bulk-default-password');
    if (!genCb || !defPw) return;
    const syncPw = () => {
        defPw.disabled = genCb.checked;
        if (genCb.checked) defPw.value = '';
        defPw.placeholder = genCb.checked ? 'Auto-generating unique password per user' : 'Min 10 chars: A-Z, a-z, 0-9 & symbol';
    };
    genCb.addEventListener('change', syncPw);
    syncPw();
})();
</script>
@endcan

<form class="filter-panel" method="GET" action="{{ route('admin.users') }}" style="margin-bottom:18px;">
    <div class="transaction-filter-grid">
        <label>Search users<input name="q" value="{{ $filters['q'] ?? '' }}" maxlength="120" placeholder="Name, employee no, or email"></label>
        <label>Role<select name="role"><option value="">All roles</option>@foreach($roles as $role)<option value="{{ $role }}" @selected(($filters['role'] ?? '') === $role)>{{ $role }}</option>@endforeach</select></label>
        <label>Profile<select name="access_profile_id"><option value="">All profiles</option><option value="none" @selected(($filters['access_profile_id'] ?? '') === 'none')>No profile (role preset only)</option>@foreach($profiles as $profile)<option value="{{ $profile->id }}" @selected(($filters['access_profile_id'] ?? '') === (string) $profile->id)>{{ $profile->name }}</option>@endforeach</select></label>
        <label>Status<select name="is_active"><option value="">All statuses</option><option value="1" @selected(($filters['is_active'] ?? '') === '1')>Active</option><option value="0" @selected(($filters['is_active'] ?? '') === '0')>Inactive</option></select></label>
    </div>
    <div class="filter-footer">
        <span class="muted">{{ number_format($users->total()) }} matching user(s)</span>
        <div class="heading-actions">
            <a class="text-link" href="{{ route('admin.users') }}">Reset</a>
            <button type="submit" class="button primary">Filter users</button>
            <button type="submit" class="button secondary" formaction="{{ route('admin.users.export') }}">Export users CSV ↓</button>
        </div>
    </div>
</form>

@forelse($users as $user)
<section class="report-panel"><div class="panel-heading"><div><h2>{{ $user->name }} @if($user->must_change_password)<span class="status-badge status-pending" style="margin-left:6px;">Password change required</span>@endif @if($user->mfa_enabled)<span class="status-badge status-paid" style="margin-left:6px;">2FA ON</span>@elseif(in_array($user->role, ['ADMIN', 'SUPERUSER'], true))<span class="status-badge status-rejected" style="margin-left:6px;">2FA OFF</span>@endif</h2><p class="muted">@if($user->employee_no)<span class="account-number">Emp: {{ $user->employee_no }}</span> · @endif{{ $user->email ?: 'No email' }} · {{ $user->role }}@if($user->accessProfile) · Profile: {{ $user->accessProfile->name }}@endif · {{ $user->is_active ? 'Active' : 'Inactive' }} · {{ count($user->permission_overrides ?? []) }} overrides · Landing: {{ $user->landing_route ? ($landingOptions[$user->landing_route] ?? $user->landing_route) : 'First allowed menu' }}</p><p class="muted" style="margin-top:4px;">Last login: {{ $user->last_login_at ? $user->last_login_at->format('d M Y H:i') : 'Never' }}@if($user->last_login_ip) ({{ $user->last_login_ip }})@endif @if($user->password_changed_at) · Password changed: {{ $user->password_changed_at->format('d M Y') }}@endif</p></div><span class="status-badge">{{ $user->canViewAllData() ? 'All users’ payment data' : 'Own payment data' }}</span></div>
@can('users.update')<details><summary>Account settings & default view</summary><form method="POST" action="{{ route('admin.users.update',$user) }}">@csrf @method('PUT')<div class="transaction-filter-grid"><label>Role preset<select name="role">@foreach($roles as $role)<option @selected($user->role===$role)>{{ $role }}</option>@endforeach</select></label><label>Reset password (optional)<input type="password" name="password" minlength="10" autocomplete="new-password" placeholder="Min 10 chars, upper/lower/digit"></label><label>Account status<select name="is_active"><option value="1" @selected($user->is_active)>Active</option><option value="0" @selected(!$user->is_active)>Inactive</option></select></label>
<label>Default landing page<select name="landing_route"><option value="">First allowed menu (automatic)</option>@foreach($landingOptions as $routeKey => $routeLabel)<option value="{{ $routeKey }}" @selected($user->landing_route===$routeKey)>{{ $routeLabel }}</option>@endforeach</select></label>
@php($uTheme = ($user->ui_preferences ?? [])['theme'] ?? '')
@php($uSidebar = array_key_exists('sidebar_collapsed', $user->ui_preferences ?? []) ? (($user->ui_preferences['sidebar_collapsed']) ? '1' : '0') : '')
<label>Default theme<select name="default_theme"><option value="" @selected($uTheme==='')>User / system preference</option><option value="light" @selected($uTheme==='light')>Light</option><option value="dark" @selected($uTheme==='dark')>Dark</option></select></label>
<label>Default sidebar<select name="default_sidebar_collapsed"><option value="" @selected($uSidebar==='')>User preference</option><option value="0" @selected($uSidebar==='0')>Expanded</option><option value="1" @selected($uSidebar==='1')>Collapsed</option></select></label></div>
<input type="hidden" name="must_change_password" value="0">
<label style="display:inline-flex;align-items:center;gap:8px;margin:12px 0;">
    <input type="checkbox" name="must_change_password" value="1" @checked($user->must_change_password)>
    <span>Require password change on next login</span>
</label>
<div><button type="submit" class="button secondary">Save account settings</button></div></form></details>@endcan
@if(auth()->user()->hasAccess('users.permissions') && $user->id!==auth()->id() && $profiles->isNotEmpty())
<details><summary>Apply default profile</summary><form method="POST" action="{{ route('admin.profiles.apply', $user) }}">@csrf<div class="transaction-filter-grid"><label>Profile<select name="access_profile_id" required>@foreach($profiles as $profile)<option value="{{ $profile->id }}" @selected($user->access_profile_id===$profile->id)>{{ $profile->name }}{{ $profile->is_default ? ' (Default)' : '' }}</option>@endforeach</select></label><label>Reason for applying profile<input name="reason" required maxlength="1000" placeholder="e.g. Standardize Accounts Team access"></label></div><button type="submit" class="button secondary">Apply profile</button></form></details>
@endif
<details class="rights-editor"><summary>Access rights · menus and actions</summary><p class="muted">Effective access below includes parent menu requirements, account status and role restrictions. A menu must be allowed before its actions become available. Data access does not automatically grant any menu.</p>
@if(auth()->user()->hasAccess('users.permissions') && $user->id!==auth()->id())<form method="POST" action="{{ route('admin.users.permissions',$user) }}">@csrf @method('PUT')@endif
@foreach($permissionGroups as $group=>$permissions)<fieldset class="rights-group"><legend>{{ $group }}</legend><div class="table-scroll"><table class="enterprise-table"><thead><tr><th>Permission</th><th>Role default</th><th>User setting</th><th>Effective access</th></tr></thead><tbody>@foreach($permissions as $key=>$label)<tr><td>{{ $label }}</td><td>{{ in_array($key,\App\Support\AccessRights::defaults($user->role),true)?'Allow':'Deny' }}</td><td>
@php($override=($user->permission_overrides??[])[$key]??null)
<select aria-label="{{ $user->name }}: {{ $label }}" name="rights[{{ $key }}]" @disabled(!auth()->user()->hasAccess('users.permissions') || $user->id===auth()->id())><option value="inherit" @selected($override===null)>Use role default</option><option value="allow" @selected($override===true)>Allow</option><option value="deny" @selected($override===false)>Deny</option></select></td><td><span class="status-badge {{ $user->hasAccess($key)?'status-paid':'status-rejected' }}">{{ $user->hasAccess($key)?'Allowed':'Denied' }}</span></td></tr>@endforeach</tbody></table></div></fieldset>@endforeach
@if(auth()->user()->hasAccess('users.permissions') && $user->id!==auth()->id())<label>Reason for access change<textarea name="reason" required maxlength="1000"></textarea></label><button class="button primary">Save access rights</button></form>@else<p class="muted">{{ $user->id===auth()->id()?'Your own rights are read-only to prevent lockout and self-escalation.':'You do not have permission to change access rights.' }}</p>@endif
</details>
@if(auth()->user()->hasAccess('users.permissions') && $user->id!==auth()->id() && $user->mfa_enabled)
<details><summary>Reset two-factor authentication (lost device)</summary><form method="POST" action="{{ route('admin.users.mfa-reset', $user) }}">@csrf<div class="transaction-filter-grid"><label>Reason for 2FA reset<input name="reason" required maxlength="1000" placeholder="e.g. Employee replaced phone; identity verified"></label></div><button type="submit" class="button secondary" style="margin-top:8px;">Reset 2FA &amp; revoke sessions</button></form></details>
@endif
@can('users.delete')@if($user->id!==auth()->id())<details class="row-actions"><summary>Delete user</summary><form action="{{ route('admin.users.destroy',$user) }}" method="POST" onsubmit="return confirm('Delete this user and their associated records? Consider deactivating instead.');">@csrf @method('DELETE')<button class="button secondary">Delete user</button></form></details>@endif
@endcan
</section>
@empty
<section class="report-panel"><p class="muted">No users match the selected filters.</p></section>
@endforelse
{{ $users->links() }}
</div></x-app-layout>
