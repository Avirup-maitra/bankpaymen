@php
    $p = $profile ?? null;
    $overrides = $p?->permission_overrides ?? [];
    $selectedRole = $p?->base_role ?? 'VIEWER';
    $selectedLanding = $p?->landing_route ?? '';
    $selectedTheme = $p?->default_theme ?? '';
    $selectedSidebar = $p?->default_sidebar_collapsed === null ? '' : ($p->default_sidebar_collapsed ? '1' : '0');
@endphp
<form method="POST" action="{{ $action }}" class="rights-editor">
    @csrf
    @if($method !== 'POST') @method($method) @endif
    <div class="transaction-filter-grid">
        <label>Profile name<input name="name" value="{{ $p?->name ?? '' }}" required maxlength="100" placeholder="e.g. Accounts Viewer"></label>
        <label>Description<input name="description" value="{{ $p?->description ?? '' }}" maxlength="255" placeholder="Optional note about who uses this profile"></label>
        <label>Base role preset<select name="base_role">@foreach($roles as $role)<option value="{{ $role }}" @selected($selectedRole === $role)>{{ $role }}</option>@endforeach</select></label>
        <label>Default landing page<select name="landing_route"><option value="">First allowed menu (automatic)</option>@foreach($landingOptions as $routeKey => $routeLabel)<option value="{{ $routeKey }}" @selected($selectedLanding === $routeKey)>{{ $routeLabel }}</option>@endforeach</select></label>
        <label>Default theme<select name="default_theme"><option value="" @selected($selectedTheme === '')>User / system preference</option><option value="light" @selected($selectedTheme === 'light')>Light</option><option value="dark" @selected($selectedTheme === 'dark')>Dark</option></select></label>
        <label>Default sidebar<select name="default_sidebar_collapsed"><option value="" @selected($selectedSidebar === '')>User preference</option><option value="0" @selected($selectedSidebar === '0')>Expanded</option><option value="1" @selected($selectedSidebar === '1')>Collapsed</option></select></label>
    </div>
    <label style="display:inline-flex;align-items:center;gap:8px;margin:12px 0;">
        <input type="checkbox" name="is_default" value="1" @checked($p?->is_default ?? false)>
        <span>Set as default profile for newly created users</span>
    </label>
    <p class="muted">Override specific menus, actions, and data scope below. Choose <strong>Use role default</strong> to inherit from the base role, <strong>Allow</strong> to turn on, or <strong>Deny</strong> to hide/block. Note: granting <em>all users’ payment data</em> lets new users see existing uploaded records instead of only their own.</p>
    @foreach($permissionGroups as $group => $permissions)
        <fieldset class="rights-group">
            <legend>{{ $group }}</legend>
            <div class="table-scroll">
                <table class="enterprise-table">
                    <thead><tr><th>Permission</th><th>Role default</th><th>Profile setting</th>@if($p)<th>Effective access</th>@endif</tr></thead>
                    <tbody>
                    @foreach($permissions as $key => $label)
                        @php($override = $overrides[$key] ?? null)
                        <tr>
                            <td>{{ $label }}</td>
                            <td>{{ in_array($key, \App\Support\AccessRights::defaults($selectedRole), true) ? 'Allow' : 'Deny' }}</td>
                            <td>
                                <select aria-label="{{ $p?->name ?? 'New profile' }}: {{ $label }}" name="rights[{{ $key }}]">
                                    <option value="inherit" @selected($override === null)>Use role default</option>
                                    <option value="allow" @selected($override === true)>Allow</option>
                                    <option value="deny" @selected($override === false)>Deny</option>
                                </select>
                            </td>
                            @if($p)
                                <td><span class="status-badge {{ $p->allowsPermission($key) ? 'status-paid' : 'status-rejected' }}">{{ $p->allowsPermission($key) ? 'Allowed' : 'Denied' }}</span></td>
                            @endif
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </fieldset>
    @endforeach
    <button type="submit" class="button primary">{{ $submitLabel }}</button>
</form>
