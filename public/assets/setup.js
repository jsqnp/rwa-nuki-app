/*
 * Letzter Schritt der Ersteinrichtung: Gruppen und Schloss wählen, dann abschliessen.
 */
(function () {
    'use strict';

    const { byId, element, send, settings } = window.App;

    window.addEventListener('settings-page', () => {
        byId('setup-list').hidden = settings.isOpen();
        byId('view-einstellung').hidden = !settings.isOpen();
        if (!settings.isOpen()) {
            byId('setup-notice').replaceChildren();
            settings.show();
        }
    });

    byId('finish-setup').addEventListener('click', async (event) => {
        const control = event.currentTarget;
        control.disabled = true;
        try {
            await send({ action: 'finish-setup' });
            location.replace('index.php');
        } catch (error) {
            byId('setup-notice').replaceChildren(element('p', { class: 'notice notice-error' }, error.message));
            control.disabled = false;
        }
    });

    settings.show();
}());
