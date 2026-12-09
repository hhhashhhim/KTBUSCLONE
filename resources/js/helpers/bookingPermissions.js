// Match the API's backwards-compatible role default. An explicit false always wins.
export function canBookTickets(user, permissions = []) {
    if (user?.is_super_admin == 1 || String(user?.role?.name || '').trim().toLowerCase() === 'admin') return true;
    for (const module of permissions || []) {
        if (!module.allow) continue;
        for (const child of module.childs || []) {
            if (child.name !== 'bookings' || !child.allow) continue;
            const permission = (child.buttons || []).find(button => button.name === 'can-book-ticket');
            return permission ? permission.allow === true || permission.allow === 1 : true;
        }
    }
    return false;
}
