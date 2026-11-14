// Share concurrent loads and briefly reuse public settings within this page only.
// Rejections are never cached, so a later call can recover from a network error.
export function createSettingsLoader(fetchSettings, now = () => Date.now()) {
    let pending = null;
    let value = null;
    let expires = 0;

    return function loadSettings() {
        if (value && now() < expires) return Promise.resolve(value);
        if (pending) return pending;

        pending = Promise.resolve().then(fetchSettings).then(data => {
            if (data && typeof data === 'object' && data['currency.list']) {
                value = data;
                expires = now() + 60000;
            }
            return data;
        }).finally(() => { pending = null; });

        return pending;
    };
}
