/*
 * The Conciar page: Settings → Extensions → Conciar. Written by hand for both Shopware 6.6 (which
 * loads this file by its name) and 6.7 (which finds it through ../.vite/entrypoints.json), so there is
 * nothing to build. Only plain HTML inside Shopware's own page, because its components differ per version.
 */
(() => {
    const { Component, Module, Locale, Application, Mixin } = Shopware;

    const style = document.createElement('style');
    style.textContent = `
        .conciar { max-width: 800px; margin: 0 auto; padding: 32px 24px 80px; font-size: 14px; line-height: 1.5; }
        .conciar section { background: var(--color-elevation-surface-raised, #fff); border-radius: 8px; box-shadow: 0 1px 3px rgba(0, 0, 0, .12); padding: 24px; margin-bottom: 24px; }
        .conciar h2 { font-size: 18px; font-weight: 600; margin: 0 0 8px; }
        .conciar p { margin: 0 0 12px; }
        .conciar .muted { opacity: .7; }
        .conciar label { display: block; margin: 0 0 12px; }
        .conciar label.field > span { display: block; font-weight: 600; margin-bottom: 4px; }
        .conciar label.choice { display: flex; gap: 10px; align-items: flex-start; cursor: pointer; }
        .conciar label.choice input { margin-top: 4px; flex: none; }
        .conciar label.choice small { display: block; opacity: .7; font-size: 13px; }
        .conciar fieldset { border: 0; padding: 0; margin: 0 0 16px; }
        .conciar legend { font-weight: 600; margin-bottom: 8px; padding: 0; }
        .conciar select { width: 100%; max-width: 420px; height: 40px; padding: 0 10px; border: 1px solid #8c98a4; border-radius: 4px; background: transparent; color: inherit; font: inherit; }
        .conciar button { height: 40px; padding: 0 20px; border-radius: 4px; border: 1px solid #8c98a4; background: transparent; color: inherit; font: inherit; font-weight: 600; cursor: pointer; margin-right: 8px; }
        .conciar button.primary { background: #0870ff; border-color: #0870ff; color: #fff; }
        .conciar button:disabled { opacity: .5; cursor: default; }
        .conciar :is(button, select, input, a):focus-visible { outline: 2px solid #0870ff; outline-offset: 2px; }
        .conciar .notice { border-left: 4px solid #de294c; padding: 8px 12px; margin-bottom: 16px; background: rgba(222, 41, 76, .08); }
        .conciar ul { margin: 8px 0 0; padding-left: 20px; list-style: disc; }
    `;
    document.head.appendChild(style);

    const en = {
        title: 'Conciar',
        description: 'Products, stock, orders, shipping, coupons and gift cards',
        intro: 'Connect this shop to your Conciar business. Products and stock stay the same in both, and orders from this shop appear in Conciar.',
        connect: 'Connect Conciar',
        connectedTo: 'Connected to {name}',
        connectedBy: 'Signed in as {email}.',
        lastSync: 'Last exchange: {time}.',
        neverSynced: 'Nothing exchanged yet.',
        disconnect: 'Disconnect',
        disconnectSure: 'Disconnect this shop from Conciar? Products and orders stay where they are, but are no longer kept the same.',
        disconnected: 'Disconnected.',
        disconnectedHere: 'Disconnected here, but Conciar could not be reached. Also remove this shop in my.conciar.com under Settings → Security → Logged-in devices.',
        connected: 'Connected. Now choose what to share.',
        syncNow: 'Sync now',
        syncStarted: 'Orders and stock are up to date. Products are being updated.',
        reconnect: 'The connection has ended. Connect again; your settings are kept.',
        subscription: 'Your Conciar subscription is not active, so nothing is exchanged. Check it in my.conciar.com.',
        products: 'Products and stock',
        productsOff: 'Your Conciar package has no products. The Store package has them.',
        owner: 'Where do you manage your products?',
        ownerConciar: 'In Conciar',
        ownerConciarHelp: 'Your Conciar products appear in this shop. Products with the same product number are overwritten.',
        ownerShopware: 'In Shopware',
        ownerShopwareHelp: 'Products from this shop appear in Conciar, with their stock.',
        ownerNone: "Don't share products",
        ownerNoneHelp: 'Stock is not shared either.',
        stockHelp: 'Conciar counts the stock for the shop and the till together. What you change here is passed on.',
        channels: 'Show new products in',
        channelsHelp: 'Nothing ticked: all your sales channels.',
        category: 'Put categories under',
        categoryDefault: 'The main navigation',
        orders: 'Orders',
        ordersOff: 'Your Conciar package does not take orders. Store, Professional and Studio do.',
        ordersOn: 'Send paid orders to Conciar',
        ordersHelp: 'With the customer, so you can ship, invoice and refund them there. Orders placed from now on.',
        salesChannel: 'Sales channel in Conciar',
        none: 'None',
        shippingMethod: 'Shipping method in Conciar',
        shippingHelp: 'Used when Conciar has no shipping method with the same name as the one in the order.',
        vouchers: 'Accept Conciar coupons and gift cards at checkout',
        vouchersHelp: 'Customers enter them in the promotion code field.',
        save: 'Save',
        saved: 'Saved. Products are being updated.',
        linked: '{n} products linked.',
        running: 'Products are being updated now.',
        problemProducts: 'These products could not be shared:',
        sent: '{n} orders in Conciar, {waiting} waiting.',
        problemOrders: 'Conciar did not accept these orders. Fix the problem, then choose Sync now.',
        failed: 'That did not work. Try again in a moment.',
    };
    const nl = {
        description: 'Producten, voorraad, bestellingen, verzending, kortingscodes en cadeaubonnen',
        intro: 'Koppel deze winkel aan je Conciar-bedrijf. Producten en voorraad blijven in beide gelijk, en bestellingen uit deze winkel verschijnen in Conciar.',
        connect: 'Conciar koppelen',
        connectedTo: 'Gekoppeld aan {name}',
        connectedBy: 'Ingelogd als {email}.',
        lastSync: 'Laatst uitgewisseld: {time}.',
        neverSynced: 'Nog niets uitgewisseld.',
        disconnect: 'Ontkoppelen',
        disconnectSure: 'Deze winkel ontkoppelen van Conciar? Producten en bestellingen blijven staan, maar worden niet meer gelijk gehouden.',
        disconnected: 'Ontkoppeld.',
        disconnectedHere: 'Hier ontkoppeld, maar Conciar was niet bereikbaar. Verwijder deze winkel ook in my.conciar.com bij Instellingen → Beveiliging → Ingelogde apparaten.',
        connected: 'Gekoppeld. Kies nu wat je wilt delen.',
        syncNow: 'Nu bijwerken',
        syncStarted: 'Bestellingen en voorraad zijn bijgewerkt. Producten worden bijgewerkt.',
        reconnect: 'De koppeling is beëindigd. Koppel opnieuw; je instellingen blijven bewaard.',
        subscription: 'Je Conciar-abonnement is niet actief, dus er wordt niets uitgewisseld. Bekijk het in my.conciar.com.',
        products: 'Producten en voorraad',
        productsOff: 'Je Conciar-pakket heeft geen producten. Het Store-pakket wel.',
        owner: 'Waar beheer je je producten?',
        ownerConciar: 'In Conciar',
        ownerConciarHelp: 'Je Conciar-producten verschijnen in deze winkel. Producten met hetzelfde productnummer worden overschreven.',
        ownerShopware: 'In Shopware',
        ownerShopwareHelp: 'Producten uit deze winkel verschijnen in Conciar, met hun voorraad.',
        ownerNone: 'Producten niet delen',
        ownerNoneHelp: 'De voorraad wordt dan ook niet gedeeld.',
        stockHelp: 'Conciar telt de voorraad voor de winkel en de kassa samen. Wat je hier wijzigt, wordt doorgegeven.',
        channels: 'Nieuwe producten tonen in',
        channelsHelp: 'Niets aangevinkt: al je verkoopkanalen.',
        category: 'Categorieën plaatsen onder',
        categoryDefault: 'De hoofdnavigatie',
        orders: 'Bestellingen',
        ordersOff: 'Je Conciar-pakket neemt geen bestellingen aan. Store, Professional en Studio wel.',
        ordersOn: 'Betaalde bestellingen naar Conciar sturen',
        ordersHelp: 'Met de klant, zodat je ze daar kunt verzenden, factureren en terugbetalen. Bestellingen vanaf nu.',
        salesChannel: 'Verkoopkanaal in Conciar',
        none: 'Geen',
        shippingMethod: 'Verzendmethode in Conciar',
        shippingHelp: 'Voor als Conciar geen verzendmethode heeft met dezelfde naam als die in de bestelling.',
        vouchers: 'Conciar-kortingscodes en -cadeaubonnen accepteren bij het afrekenen',
        vouchersHelp: 'Klanten vullen ze in bij het veld voor de actiecode.',
        save: 'Opslaan',
        saved: 'Opgeslagen. Producten worden bijgewerkt.',
        linked: '{n} producten gekoppeld.',
        running: 'Producten worden nu bijgewerkt.',
        problemProducts: 'Deze producten konden niet worden gedeeld:',
        sent: '{n} bestellingen in Conciar, {waiting} wachten nog.',
        problemOrders: 'Conciar heeft deze bestellingen niet aangenomen. Los het probleem op en kies Nu bijwerken.',
        failed: 'Dat lukte niet. Probeer het zo nog eens.',
    };
    const de = {
        description: 'Produkte, Bestand, Bestellungen, Versand, Gutscheine und Geschenkkarten',
        intro: 'Verbinden Sie diesen Shop mit Ihrem Conciar-Unternehmen. Produkte und Bestand bleiben in beiden gleich, und Bestellungen aus diesem Shop erscheinen in Conciar.',
        connect: 'Conciar verbinden',
        connectedTo: 'Verbunden mit {name}',
        connectedBy: 'Angemeldet als {email}.',
        lastSync: 'Letzter Austausch: {time}.',
        neverSynced: 'Noch nichts ausgetauscht.',
        disconnect: 'Trennen',
        disconnectSure: 'Diesen Shop von Conciar trennen? Produkte und Bestellungen bleiben bestehen, werden aber nicht mehr abgeglichen.',
        disconnected: 'Getrennt.',
        disconnectedHere: 'Hier getrennt, aber Conciar war nicht erreichbar. Entfernen Sie diesen Shop auch in my.conciar.com unter Einstellungen → Sicherheit → Angemeldete Geräte.',
        connected: 'Verbunden. Wählen Sie jetzt, was geteilt wird.',
        syncNow: 'Jetzt abgleichen',
        syncStarted: 'Bestellungen und Bestand sind aktuell. Produkte werden aktualisiert.',
        reconnect: 'Die Verbindung wurde beendet. Verbinden Sie erneut; Ihre Einstellungen bleiben erhalten.',
        subscription: 'Ihr Conciar-Abonnement ist nicht aktiv, daher wird nichts ausgetauscht. Prüfen Sie es in my.conciar.com.',
        products: 'Produkte und Bestand',
        productsOff: 'Ihr Conciar-Paket enthält keine Produkte. Das Store-Paket schon.',
        owner: 'Wo verwalten Sie Ihre Produkte?',
        ownerConciar: 'In Conciar',
        ownerConciarHelp: 'Ihre Conciar-Produkte erscheinen in diesem Shop. Produkte mit gleicher Produktnummer werden überschrieben.',
        ownerShopware: 'In Shopware',
        ownerShopwareHelp: 'Produkte aus diesem Shop erscheinen in Conciar, mit ihrem Bestand.',
        ownerNone: 'Produkte nicht teilen',
        ownerNoneHelp: 'Der Bestand wird dann auch nicht geteilt.',
        stockHelp: 'Conciar zählt den Bestand für Shop und Kasse gemeinsam. Was Sie hier ändern, wird weitergegeben.',
        channels: 'Neue Produkte anzeigen in',
        channelsHelp: 'Nichts angekreuzt: alle Verkaufskanäle.',
        category: 'Kategorien einordnen unter',
        categoryDefault: 'Hauptnavigation',
        orders: 'Bestellungen',
        ordersOff: 'Ihr Conciar-Paket nimmt keine Bestellungen an. Store, Professional und Studio schon.',
        ordersOn: 'Bezahlte Bestellungen an Conciar senden',
        ordersHelp: 'Mit dem Kunden, damit Sie dort versenden, Rechnungen schreiben und erstatten können. Bestellungen ab jetzt.',
        salesChannel: 'Verkaufskanal in Conciar',
        none: 'Keiner',
        shippingMethod: 'Versandart in Conciar',
        shippingHelp: 'Falls Conciar keine Versandart mit dem Namen aus der Bestellung hat.',
        vouchers: 'Conciar-Gutscheine und -Geschenkkarten an der Kasse annehmen',
        vouchersHelp: 'Kunden geben sie im Feld für den Aktionscode ein.',
        save: 'Speichern',
        saved: 'Gespeichert. Produkte werden aktualisiert.',
        linked: '{n} Produkte verknüpft.',
        running: 'Produkte werden gerade aktualisiert.',
        problemProducts: 'Diese Produkte konnten nicht geteilt werden:',
        sent: '{n} Bestellungen in Conciar, {waiting} warten noch.',
        problemOrders: 'Conciar hat diese Bestellungen nicht angenommen. Beheben Sie das Problem und wählen Sie Jetzt abgleichen.',
        failed: 'Das hat nicht funktioniert. Versuchen Sie es gleich noch einmal.',
    };
    Locale.extend('en-GB', { conciar: en });
    Locale.extend('de-DE', { conciar: { ...en, ...de } });
    if (Locale.getByName('nl-NL')) {
        Locale.extend('nl-NL', { conciar: { ...en, ...nl } });
    } else {
        Locale.register('nl-NL', { conciar: { ...en, ...nl } });
    }

    Component.register('conciar-connection', {
        template: `
            <sw-page class="conciar-page">
                <template #smart-bar-header><h2>{{ t('title') }}</h2></template>
                <template #content>
                    <div class="conciar" :aria-busy="busy ? 'true' : 'false'">
                        <section v-if="status && !status.connected">
                            <h2>{{ t('title') }}</h2>
                            <p>{{ t('intro') }}</p>
                            <button class="primary" type="button" :disabled="busy" @click="connect">{{ t('connect') }}</button>
                        </section>

                        <template v-if="status && status.connected">
                            <section>
                                <div v-if="status.problem" class="notice" role="alert">{{ t(status.problem) }}</div>
                                <h2>{{ t('connectedTo', { name: status.account.organization.name }) }}</h2>
                                <p class="muted">
                                    {{ t('connectedBy', { email: status.account.connected_by }) }}
                                    {{ status.last_sync ? t('lastSync', { time: new Date(status.last_sync * 1000).toLocaleString() }) : t('neverSynced') }}
                                </p>
                                <button v-if="status.problem === 'reconnect'" class="primary" type="button" :disabled="busy" @click="connect">{{ t('connect') }}</button>
                                <button v-else type="button" :disabled="busy" @click="sync">{{ t('syncNow') }}</button>
                                <button type="button" :disabled="busy" @click="disconnect">{{ t('disconnect') }}</button>
                            </section>

                            <section>
                                <h2>{{ t('products') }}</h2>
                                <p v-if="!status.account.features.catalogue">{{ t('productsOff') }}</p>
                                <template v-else>
                                    <fieldset>
                                        <legend>{{ t('owner') }}</legend>
                                        <label v-for="o in owners" :key="o.value" class="choice">
                                            <input type="radio" name="conciar-owner" :value="o.value" v-model="form.owner">
                                            <span>{{ t(o.label) }}<small>{{ t(o.label + 'Help') }}</small></span>
                                        </label>
                                    </fieldset>
                                    <p v-if="form.owner" class="muted">{{ t('stockHelp') }}</p>
                                    <template v-if="form.owner === 'conciar'">
                                        <fieldset>
                                            <legend>{{ t('channels') }}</legend>
                                            <label v-for="c in status.sales_channels" :key="c.id" class="choice">
                                                <input type="checkbox" :value="c.id" v-model="form.channels"><span>{{ c.name }}</span>
                                            </label>
                                            <p class="muted">{{ t('channelsHelp') }}</p>
                                        </fieldset>
                                        <label class="field">
                                            <span>{{ t('category') }}</span>
                                            <select v-model="form.category">
                                                <option :value="null">{{ t('categoryDefault') }}</option>
                                                <option v-for="c in status.categories" :key="c.id" :value="c.id">{{ c.name }}</option>
                                            </select>
                                        </label>
                                    </template>
                                    <p class="muted" aria-live="polite">
                                        {{ t('linked', { n: status.products.linked }) }}
                                        <template v-if="status.products.running">{{ t('running') }}</template>
                                    </p>
                                    <div v-if="status.products.problems.length" class="notice">
                                        {{ t('problemProducts') }}
                                        <ul><li v-for="(p, i) in status.products.problems" :key="i"><strong>{{ p.name }}</strong>: {{ p.message }}</li></ul>
                                    </div>
                                </template>
                            </section>

                            <section>
                                <h2>{{ t('orders') }}</h2>
                                <p v-if="!status.account.features.orders">{{ t('ordersOff') }}</p>
                                <template v-else>
                                    <label class="choice">
                                        <input type="checkbox" v-model="form.orders">
                                        <span>{{ t('ordersOn') }}<small>{{ t('ordersHelp') }}</small></span>
                                    </label>
                                    <label v-if="status.account.features.vouchers" class="choice">
                                        <input type="checkbox" v-model="form.vouchers">
                                        <span>{{ t('vouchers') }}<small>{{ t('vouchersHelp') }}</small></span>
                                    </label>
                                    <label v-if="status.account.shipping_methods.length" class="field">
                                        <span>{{ t('shippingMethod') }}</span>
                                        <select v-model="form.shipping_method_id">
                                            <option :value="null">{{ t('none') }}</option>
                                            <option v-for="m in status.account.shipping_methods" :key="m.id" :value="m.id">{{ m.name }}</option>
                                        </select>
                                        <small class="muted">{{ t('shippingHelp') }}</small>
                                    </label>
                                    <p class="muted">{{ t('sent', { n: status.orders.sent, waiting: status.orders.waiting }) }}</p>
                                    <div v-if="status.orders.errors.length" class="notice">
                                        {{ t('problemOrders') }}
                                        <ul>
                                            <li v-for="o in status.orders.errors" :key="o.id">
                                                <router-link :to="{ name: 'sw.order.detail', params: { id: o.id } }">{{ o.number }}</router-link>: {{ o.message }}
                                            </li>
                                        </ul>
                                    </div>
                                </template>
                            </section>

                            <section>
                                <label v-if="status.account.sales_channels.length" class="field">
                                    <span>{{ t('salesChannel') }}</span>
                                    <select v-model="form.sales_channel_id">
                                        <option :value="null">{{ t('none') }}</option>
                                        <option v-for="c in status.account.sales_channels" :key="c.id" :value="c.id">{{ c.name }}</option>
                                    </select>
                                </label>
                                <button class="primary" type="button" :disabled="busy" @click="save">{{ t('save') }}</button>
                            </section>
                        </template>
                    </div>
                </template>
            </sw-page>`,

        mixins: [Mixin.getByName('notification')],

        data() {
            return {
                status: null,
                form: {},
                busy: true,
                timer: null,
                owners: [
                    { value: 'conciar', label: 'ownerConciar' },
                    { value: 'shopware', label: 'ownerShopware' },
                    { value: '', label: 'ownerNone' },
                ],
            };
        },

        metaInfo() {
            return { title: 'Conciar' };
        },

        async created() {
            const { state, code } = this.$route.query;
            if (state) {
                // Out of the address bar first: a reload must not send it again.
                await this.$router.replace({ name: 'conciar.connection.index' });
                await this.act('finish', { state, code: code || '' }, 'connected');
            }
            await this.load(true);
        },

        beforeUnmount() {
            clearTimeout(this.timer);
        },

        methods: {
            t(key, values) {
                return this.$tc(`conciar.${key}`, 0, values || {});
            },

            async call(method, path, data) {
                const { client, loginService } = Application.getContainer('service').conciarHttp;
                const headers = { Authorization: `Bearer ${loginService.getToken()}`, Accept: 'application/json' };
                return (await client.request({ method, url: `_action/conciar/${path}`, data, headers })).data;
            },

            async load(reset) {
                try {
                    this.status = await this.call('get', 'status');
                    if (reset && this.status.connected) {
                        this.form = {
                            ...this.status.settings,
                            sales_channel_id: this.status.account.sales_channel_id,
                            shipping_method_id: this.status.account.shipping_method_id,
                        };
                    }
                } catch (e) {
                    this.createNotificationError({ message: this.t('failed') });
                }
                this.busy = false;
                clearTimeout(this.timer);
                if (this.status?.products?.running) {
                    this.timer = setTimeout(() => this.load(false), 5000);
                }
            },

            async act(path, data, message) {
                this.busy = true;
                try {
                    const answer = await this.call('post', path, data);
                    if (message) {
                        this.createNotificationSuccess({ message: this.t(message) });
                    }
                    return answer;
                } catch (e) {
                    this.createNotificationError({ message: e?.response?.data?.message || this.t('failed') });
                    return null;
                } finally {
                    this.busy = false;
                }
            },

            async connect() {
                const answer = await this.act('connect', {});
                if (answer) {
                    window.location.href = answer.url;
                }
            },

            async disconnect() {
                if (!window.confirm(this.t('disconnectSure'))) {
                    return;
                }
                const answer = await this.act('disconnect', {});
                if (answer) {
                    this.createNotificationInfo({ message: this.t(answer.told ? 'disconnected' : 'disconnectedHere') });
                }
                await this.load(true);
            },

            async save() {
                if (await this.act('settings', this.form, 'saved')) {
                    await this.load(true);
                }
            },

            async sync() {
                await this.act('sync', {}, 'syncStarted');
                await this.load(false);
            },
        },
    });

    Application.addServiceProvider('conciarHttp', (container) => ({
        client: Application.getContainer('init').httpClient,
        loginService: container.loginService,
    }));

    Module.register('conciar-connection', {
        type: 'plugin',
        name: 'conciar',
        title: 'conciar.title',
        description: 'conciar.description',
        color: '#0870ff',
        icon: 'regular-sync',
        routes: {
            index: {
                component: 'conciar-connection',
                path: 'index',
                meta: { parentPath: 'sw.settings.index.plugins', privilege: 'system.plugin_maintain' },
            },
        },
        settingsItem: { group: 'plugins', to: 'conciar.connection.index', icon: 'regular-sync', label: 'conciar.title', privilege: 'system.plugin_maintain' },
    });
})();
