var SIZE_KIB = { b: 1 / 1024, kib: 1, kb: 1, mib: 1024, mb: 1024, gib: 1048576, gb: 1048576 };
var CONDITION = /^(quota|u[żz]ycie|usage)?\s*(>=|<=|>|<|=)?\s*(\d+(?:[.,]\d+)?)\s*(b|kib|kb|mib|mb|gib|gb)?\s*(%)?$/i;
var ADDRESS = /^(?:\d{1,3}(?:\.\d{1,3}){3}|(?=.*:)[0-9a-f:]+(?:\d{1,3}(?:\.\d{1,3}){3})?)$/i;

// Syntax of the account search: groups split by ";" must all match. A group with a size, "%" or a comparison is checked here,
// against the rows of this page; every other group goes to the server, where a space inside it means "or".
export function parseUsersSearch(raw) {
    var server = [], filters = [];
    raw.split(';').forEach(function (g) {
        g = g.trim();
        if (!g) return;
        var m = g.match(CONDITION);
        if (m) {
            var kw = m[1] ? m[1].toLowerCase() : '';
            var num = parseFloat(m[3].replace(',', '.'));
            var unit = m[4] ? m[4].toLowerCase() : '';
            if (m[5]) { filters.push({ target: 'pct', op: m[2] || '>=', val: num }); return; }
            if (unit || kw) {
                var quota = kw.indexOf('q') === 0;
                filters.push({ target: quota ? 'quota' : 'usage', op: m[2] || (quota ? '=' : '>='), val: num * (SIZE_KIB[unit] || 1024) });
                return;
            }
            if (m[2]) { filters.push({ target: 'pct', op: m[2], val: num }); return; }
        }
        server.push(g);
    });
    return { server: server.join(';'), filters: filters };
}

export function cmpOp(actual, op, expected) {
    switch (op) {
        case '>':  return actual >  expected;
        case '<':  return actual <  expected;
        case '>=': return actual >= expected;
        case '<=': return actual <= expected;
        default:   return actual === expected;
    }
}

/**
 * @param {{target: string, op: string, val: number}[]} filters
 * @param {number|null} quotaMb
 * @param {{used_kb: number, limit_kb: number, pct: number}|null|undefined} usage
 * @return {{match: boolean, unknown: boolean}} unknown: a usage condition could not be checked
 */
export function matchFilters(filters, quotaMb, usage) {
    var unknown = false;
    var match = filters.every(function (f) {
        if (f.target === 'quota') return quotaMb !== null && cmpOp(quotaMb * 1024, f.op, f.val);
        if (!usage) { unknown = true; return true; }
        if (f.target === 'pct') return usage.limit_kb > 0 && cmpOp(usage.pct, f.op, f.val);
        return cmpOp(usage.used_kb, f.op, f.val);
    });
    return { match: match, unknown: match && unknown };
}

export function toggleAddress(text, ip) {
    var groups = text.split(';');
    var words = function (g) { return g.split(/[\s,]+/).filter(Boolean); };
    var onlyIps = function (g) { var w = words(g); return w.length > 0 && w.every(function (x) { return ADDRESS.test(x); }); };
    var at = groups.findIndex(function (g) { return onlyIps(g) && words(g).indexOf(ip) > -1; });
    var last = groups.length - 1;
    if (at > -1) {
        var rest = words(groups[at]).filter(function (x) { return x !== ip; });
        if (rest.length) groups[at] = (at ? ' ' : '') + rest.join(' ');
        else groups.splice(at, 1);
    } else if (onlyIps(groups[last])) {
        groups[last] = groups[last].trimEnd() + ' ' + ip;
    } else if (groups[last].trim()) {
        groups.push(' ' + ip);
    } else {
        groups[last] = (last ? ' ' : '') + ip;
    }
    return groups.join(';').trim();
}
