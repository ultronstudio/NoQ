import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';

// The scenarios run by e2e.mjs. Steps build on each other, in the order a real operation would.

export default async function (t) {
    const { Actor, instance, step, expect, sleep, prague, isoWeekday, PASSWORD, NEW_PASSWORD, setGroup, expectingFailures } = t;

    const app = instance('staging', 8123);
    app.artisan('migrate', '--force');
    await app.start();

    const admin = await Actor.create('admin', app);
    const sql = (query, ...params) => { const db = app.db(); try { return db.prepare(query).all(...params); } finally { db.close(); } };
    const exec = (query, ...params) => { const db = app.db(); try { db.prepare(query).run(...params); } finally { db.close(); } };
    const entry = (label) => sql(`select e.*, s.ticket_prefix from queue_entries e join queue_sessions s on s.id = e.queue_session_id
        where coalesce(s.ticket_prefix, '#') || e.number = ? order by e.id desc limit 1`, label)[0];
    const ageCall = (label, seconds) => exec(`update queue_entry_status_changes set created_at = datetime('now', ?) where to_status = 'called' and queue_entry_id = ?`,
        `-${seconds} seconds`, entry(label).id);
    const links = {};
    // Staging has no mail server here, so the administrator is shown the link to hand over.
    const shownLink = async () => {
        await admin.waitFor(`!!document.querySelector('#hand-over-link')`);
        return new URL(await admin.js(`document.querySelector('#hand-over-link').value`)).pathname;
    };
    const choosePassword = async (actor, path, password) => {
        await actor.goto(path);
        await actor.fill('#password', password);
        await actor.fill('#password_confirmation', password);
        await actor.js(`document.querySelector('#password').form.querySelector('button[type=submit]').click()`);
        await actor.waitFor(`location.pathname === '/login'`);
    };
    const people = {
        owner: ['Olga Vlastníková', 'vlastnik@noq.example'],
        lead: ['Viktor Vedoucí', 'vedouci@noq.example'],
        w1: ['Pavel První', 'prvni@noq.example'],
        w2: ['Dana Druhá', 'druha@noq.example'],
        spare: ['Zbytečný Účet', 'zbytecny@noq.example'],
    };

    // ------------------------------------------------------------ installation
    setGroup('instalace');

    await step('nesprávný instalační klíč je odmítnut', async () => {
        await admin.goto('/first-setup');
        await admin.fill('#name', 'Testovací správce');
        await admin.fill('#email', 'spravce@noq.example');
        await admin.fill('#setup_token', 'x'.repeat(48));
        await admin.fill('#password', PASSWORD);
        await admin.fill('#password_confirmation', PASSWORD);
        await admin.click('Dokončit instalaci');
        await admin.see('instalační klíč není správný');
    });

    await step('správný klíč vytvoří superadministrátora a stránka zanikne', async () => {
        await admin.fill('#setup_token', 'e2e'.repeat(16));
        await admin.fill('#password', PASSWORD);
        await admin.fill('#password_confirmation', PASSWORD);
        await admin.click('Dokončit instalaci');
        await admin.waitFor(`location.pathname === '/login'`);
        await admin.goto('/first-setup');
        await admin.see('404');
    });

    await step('špatné heslo se odmítne, správné přihlásí', async () => {
        await admin.login('spravce@noq.example', 'spatne-heslo');
        await admin.see('přihlašovací údaje nejsou správné');
        await admin.login('spravce@noq.example', PASSWORD);
        await admin.waitFor(`location.pathname === '/dashboard'`);
    });

    await step('staging je označen a ukazuje verzi, neindexuje se', async () => {
        await admin.see('STAGING');
        await admin.see('Verze');
        expect(await admin.js(`document.querySelector('meta[name=robots]').content.includes('noindex')`), 'chybí noindex');
    });

    // ------------------------------------------------------------------- users
    setGroup('uživatelé');

    await step('správce pozve pět účtů a dostane jednorázové odkazy', async () => {
        await admin.goto('/platform/users');
        for (const [key, [name, email]] of Object.entries(people)) {
            await admin.fill('input[aria-label="Jméno"]', name);
            await admin.fill('input[aria-label="E-mail"]', email);
            await admin.click('Pozvat uživatele');
            await admin.waitFor(`document.querySelector('.alert strong')?.textContent === ${JSON.stringify(email)}`);
            links[key] = await shownLink();
        }
    });

    await step('duplicitní e-mail se odmítne', async () => {
        await admin.fill('input[aria-label="Jméno"]', 'Jiný');
        await admin.fill('input[aria-label="E-mail"]', 'PRVNI@noq.example');
        await admin.click('Pozvat uživatele');
        await admin.see('Účet s tímto e-mailem už existuje');
    });

    await step('vyhledávání a filtry', async () => {
        await admin.goto('/platform/users');
        await admin.fill('input[aria-label="Hledat uživatele"]', 'druh');
        await admin.gone('Pavel První');
        await admin.see('Dana Druhá');
        await admin.fill('input[aria-label="Hledat uživatele"]', '');
        await admin.select('select[aria-label="Filtr podle oprávnění"]', 'Superadministrátoři');
        await admin.gone('Dana Druhá');
        await admin.see('Testovací správce');
        await admin.select('select[aria-label="Filtr podle stavu"]', 'Deaktivované');
        await admin.see('Žádný účet neodpovídá');
    });

    await step('úprava a odstranění nepoužitého účtu s důvodem', async () => {
        await admin.goto('/platform/users');
        await admin.click('Spravovat', 'Zbytečný Účet');
        await admin.waitFor(`/\\/platform\\/users\\/\\d+$/.test(location.pathname)`);
        await admin.fill('#name', 'Přejmenovaný Účet');
        await admin.click('Uložit');
        await admin.toast('Údaje byly uloženy');
        await admin.click('Odstranit účet');
        await admin.reason('Vytvořeno omylem');
        await admin.waitFor(`location.pathname === '/platform/users'`);
        await admin.gone('Přejmenovaný Účet');
    });

    const owner = await Actor.create('owner', app);

    await step('pozvaný si přes odkaz nastaví heslo a odkaz podruhé neplatí', async () => {
        await owner.goto(links.owner);
        expect(!(await owner.path()).includes(links.owner.split('/').pop()), 'token zůstal v adrese');
        await choosePassword(owner, links.owner, NEW_PASSWORD);
        await owner.see('Účet je aktivovaný');
        await owner.goto(links.owner);
        await owner.see('Odkaz je neplatný');
        await owner.login(people.owner[1], NEW_PASSWORD);
        await owner.waitFor(`location.pathname === '/dashboard'`);
    });

    // ------------------------------------------------------------------- queue
    setGroup('fronta');
    let queuePath;
    let publicPath;

    await step('vlastník vytvoří frontu', async () => {
        await owner.click('Nová fronta');
        await owner.fill('#createQueueName', 'Studijní oddělení');
        await owner.click('Vytvořit frontu');
        await owner.waitFor(`/^\\/queues\\/\\d+$/.test(location.pathname)`);
        queuePath = await owner.path();
        publicPath = new URL(await owner.js(`document.querySelector('input[aria-label="Veřejný odkaz"]').value`)).pathname;
    });

    await step('QR kód se vykreslí a odkaz sedí', async () => {
        expect(await owner.js(`document.querySelector('canvas[role=img]').width > 100`), 'QR není vykreslen');
        expect(publicPath.startsWith('/q/'), 'špatný veřejný odkaz');
    });

    await step('neplatné nastavení se neuloží', async () => {
        await owner.goto(`${queuePath}/settings`);
        await owner.fill('#ticketPrefix', '<x>');
        await owner.fill('#startNumber', '0');
        await owner.click('Uložit změny');
        await owner.see('Prefix smí obsahovat jen písmena');
        expect(await owner.path() === `${queuePath}/settings`, 'přesměrováno i s chybou');
    });

    await step('kapacita, prefix a první číslo', async () => {
        await owner.fill('#maxWaiting', '3');
        await owner.fill('#ticketPrefix', 'B');
        await owner.fill('#startNumber', '10');
        await owner.click('Uložit změny');
        await owner.waitFor(`location.pathname === ${JSON.stringify(queuePath)}`);
    });

    await step('tři obslužná místa, přejmenování, pořadí bez nefunkčních šipek', async () => {
        await owner.goto(`${queuePath}/service-points`);
        for (const name of ['Přepážka 1', 'Přepážka 2', 'Omyl']) {
            await owner.fill('input[aria-label="Název"]', name);
            await owner.click('Přidat místo');
            await owner.see(name);
        }
        expect(!(await owner.button('Posunout výš: Přepážka 1')), 'první místo má šipku nahoru');
        expect(!(await owner.button('Posunout níž: Omyl')), 'poslední místo má šipku dolů');
        await owner.click('Posunout výš: Přepážka 2');
        await owner.waitFor(`window.__text().indexOf('Přepážka 2') < window.__text().indexOf('Přepážka 1')`);
        await owner.click('Posunout níž: Přepážka 2');
        await owner.click('Upravit', 'Přepážka 1');
        await owner.fill('#editLocation', 'Přízemí, dveře 12');
        await owner.click('Uložit');
        await owner.see('Přízemí, dveře 12');
    });

    await step('místo bez historie lze odstranit', async () => {
        await owner.click('Odstranit', 'Omyl');
        await owner.reason('Vytvořeno omylem');
        await owner.toast('Obslužné místo bylo odstraněno');
        await owner.gone('Omyl');
    });

    await step('pracovník může být jen u jednoho místa', async () => {
        await owner.fill('input[aria-label="E-mail pracovníka pro Přepážka 1"]', people.w1[1]);
        await owner.click('Přidělit', 'Přepážka 1');
        await owner.see('Pavel První');
        await owner.fill('input[aria-label="E-mail pracovníka pro Přepážka 2"]', people.w1[1]);
        await owner.click('Přidělit', 'Přepážka 2');
        await owner.toast('už pracuje u místa');
        await owner.fill('input[aria-label="E-mail pracovníka pro Přepážka 2"]', people.w2[1]);
        await owner.click('Přidělit', 'Přepážka 2');
        await owner.see('Dana Druhá');
    });

    await step('vlastník nemůže jmenovat vedoucího, správce ano', async () => {
        await owner.goto(`${queuePath}/access`);
        expect(!(await owner.js(`!!document.querySelector('#accessRole')`)), 'vlastník vidí výběr role');
        await admin.goto(`${queuePath}/access`);
        await admin.fill('#accessEmail', people.lead[1]);
        await admin.select('#accessRole', 'Vedoucí operátor');
        await admin.click('Přidat přístup');
        await admin.see('Viktor Vedoucí');
    });

    await step('otevření běhu: bez čekajících není tlačítko pro přivolání', async () => {
        await owner.goto(queuePath);
        await owner.click('Otevřít frontu');
        await owner.see('Otevřená');
        expect(!(await owner.button('Zavolat dalšího')), 'tlačítko je vidět');
    });

    // ---------------------------------------------------------------- visitors
    setGroup('návštěvníci');
    const visitors = [];

    await step('tři vstoupí, čtvrtý narazí na kapacitu', async () => {
        for (let i = 1; i <= 4; i++) {
            const visitor = await Actor.create(`visitor${i}`, app, { width: 390, height: 844 });
            visitors.push(visitor);
            await visitor.goto(publicPath);
            if (i < 4) {
                await visitor.click('Vstoupit do fronty');
                await visitor.see(`B${9 + i}`);
            }
        }
        await visitors[3].see('Fronta je plná');
        expect(!(await visitors[3].button('Vstoupit do fronty')), 'plná fronta nabízí vstup');
    });

    await step('české skloňování a pozice', async () => {
        await visitors[2].see('Pozice ve frontě: 3');
        await owner.see('3 / 3');
    });

    await step('token není v HTML a lístek přežije znovunačtení', async () => {
        // Neither a ticket token nor its stored hash (Livewire's own checksum is also 64 hex characters).
        const html = await visitors[0].js('document.documentElement.outerHTML');
        const hashes = new Set(sql('select tracking_token_hash as h from queue_entries').map((row) => row.h));
        const leaked = (html.match(/[0-9a-f]{64}/g) ?? []).filter((hex) => hashes.has(hex) || hashes.has(createHash('sha256').update(hex).digest('hex')));
        expect(leaked.length === 0, 'v HTML je token nebo jeho hash');
        expect(await visitors[0].js(`!document.cookie.includes('noq_ticket')`), 'cookie je čitelná skriptem');
        await visitors[0].goto(publicPath);
        await visitors[0].see('B10');
        await visitors[0].see('Pozice ve frontě: 1');
    });

    // --------------------------------------------------------------- operation
    setGroup('odbavování');
    const w1 = await Actor.create('worker1', app);
    const w2 = await Actor.create('worker2', app);
    const lead = await Actor.create('lead', app);

    await step('pracovníci a vedoucí si nastaví hesla', async () => {
        for (const [actor, key] of [[w1, 'w1'], [w2, 'w2'], [lead, 'lead']]) {
            await choosePassword(actor, links[key], NEW_PASSWORD);
            await actor.login(people[key][1], NEW_PASSWORD);
            await actor.waitFor(`location.pathname === '/dashboard'`);
        }
    });

    await step('pracovník vidí jen odbavování; správa vrací 403', async () => {
        await w1.goto(queuePath);
        for (const label of ['Nastavení', 'Obslužná místa', 'Otevřít frontu', 'Pozastavit', 'Zavřít']) {
            expect(!(await w1.button(label)), `pracovník vidí „${label}“`);
        }
        for (const path of ['/settings', '/service-points', '/access', '/sessions']) {
            const status = await w1.js(`fetch(${JSON.stringify(queuePath + path)}, { redirect: 'manual' }).then((r) => r.status)`);
            expect(status === 403, `${path} vrací ${status}`);
        }
        expect(await w1.js(`fetch('/platform/users').then((r) => r.status)`) === 403, '/platform/users není 403');
    });

    await step('podvržené volání z konzole prohlížeče skončí upozorněním', async () => {
        await w1.craft('"virtualQueueId"', 'pauseSession', 'pokus');
        await w1.toast('K této akci nemáte oprávnění');
        await w1.goto(queuePath);
        await w1.see('Otevřená');
    });

    await step('přivolání se návštěvníkovi ukáže s odpočtem po vteřině', async () => {
        await w1.click('Zavolat dalšího');
        await w1.toast('B10');
        await visitors[0].see('Jste na řadě', 12000);
        await visitors[0].see('Přepážka 1');
        await visitors[0].see('Přízemí, dveře 12');
        const first = await visitors[0].js(`document.querySelector('[data-countdown]').textContent`);
        await sleep(2300);
        const second = await visitors[0].js(`document.querySelector('[data-countdown]').textContent`);
        expect(first !== second, `odpočet stojí na ${first}`);
        await visitors[0].shot('visitor-called');
    });

    await step('obsazená přepážka: žádné přivolání, zavření ani předčasné Nepřišel', async () => {
        await w1.goto(queuePath);
        expect(!(await w1.button('Zavolat dalšího')), 'pracovník může volat k obsazené přepážce');
        expect(!(await w1.button('Nepřišel')), 'Nepřišel dostupné před 4. minutou');
        await owner.goto(queuePath);
        expect(!(await owner.button('Zavřít')), 'běh lze zavřít s přivolaným');
        await w1.craft('"virtualQueueId"', 'callNext');
        await w1.toast('Žádná přepážka s pracovníkem není volná');
        await w1.craft('"virtualQueueId"', 'noShowEntry', entry('B10').id, 'pokus');
        await w1.toast('nejdříve po 4 minutách');
    });

    await step('dostavil se, obsloužen, návrat na vstup', async () => {
        await w1.click('Dostavil se');
        await visitors[0].see('Obsluhován', 12000);
        expect(!(await visitors[0].button('Zrušit lístek')) && !(await visitors[0].button('Nepřijdu')), 'obsluhovaný může rušit');
        await w1.click('Dokončit');
        await visitors[0].see('byl vyřízen', 12000);
        await visitors[0].click('Zpět na vstup');
        await visitors[0].see('Vstoupit do fronty');
    });

    await step('návštěvník ruší s vlastním důvodem', async () => {
        await visitors[1].click('Zrušit lístek');
        await visitors[1].reason(null, 'Ujel mi vlak');
        await visitors[1].see('Vstoupit do fronty');
        expect(sql(`select reason from queue_entry_status_changes where queue_entry_id = ? and to_status = 'cancelled'`, entry('B11').id)[0].reason === 'Ujel mi vlak', 'důvod neuložen');
    });

    await step('Nepřišel se objeví po 4. minutě a vyžaduje důvod', async () => {
        await w2.goto(queuePath);
        await w2.click('Zavolat dalšího');
        await w2.toast('B12');
        ageCall('B12', 250);
        await w2.waitFor(`!!window.__find('Nepřišel')`, 12000);
        await w2.click('Nepřišel');
        await w2.reason('Odešel z budovy');
        await visitors[2].see('Nedostavili jste se včas', 12000);
    });

    await step('po 5 minutách propadne sám a odpočet obnoví stránku', async () => {
        await visitors[3].goto(publicPath);
        await visitors[3].click('Vstoupit do fronty');
        await w2.goto(queuePath);
        await w2.click('Zavolat dalšího');
        await w2.toast('B13');
        ageCall('B13', 295);
        await visitors[3].see('Nedostavili jste se včas', 20000);
        expect(sql(`select actor from queue_entry_status_changes where queue_entry_id = ? and to_status = 'no_show'`, entry('B13').id)[0].actor === 'system', 'neoznačil systém');
    });

    // ----------------------------------------------------------------- outages
    setGroup('výpadky');
    const waiter = visitors[0];
    const warning = `!document.querySelector('[data-connection-warning]').hidden`;

    await step('výpadek serveru: upozornění, lístek zůstane vidět', async () => {
        await waiter.click('Vstoupit do fronty');
        await waiter.see('B14');
        await owner.goto(queuePath);
        expectingFailures('outage');
        await app.stop();
        await waiter.waitFor(warning, 15000);
        expect(await waiter.has('B14'), 'lístek zmizel');
        expect(!(await waiter.js(`!!document.querySelector('.swal2-container, #livewire-error')`)), 'blokující okno');
        await waiter.shot('visitor-outage');
    });

    await step('akce obsluhy během výpadku nic nerozbije', async () => {
        await owner.click('Pozastavit');
        await owner.reason('Technická závada');
        await owner.waitFor(warning, 10000);
    });

    await step('po zapnutí serveru se stránky samy vzpamatují', async () => {
        await app.start();
        expectingFailures(null);
        await waiter.waitFor(`document.querySelector('[data-connection-warning]').hidden`, 20000);
        await owner.waitFor(`document.querySelector('[data-connection-warning]').hidden`, 20000);
        await owner.see('Otevřená');
        expect(sql(`select status from queue_sessions order by id desc limit 1`)[0].status === 'open', 'běh se změnil během výpadku');
        await owner.click('Pozastavit');
        await owner.reason('Přestávka na oběd');
        await waiter.see('Odbavování je dočasně pozastavené', 12000);
        await owner.click('Obnovit');
        await waiter.gone('dočasně pozastavené', 12000);
    });

    await step('vstup během výpadku vytvoří po obnovení nejvýš jeden lístek', async () => {
        const late = visitors[1];
        await late.goto(publicPath);
        const before = sql('select count(*) as n from queue_entries')[0].n;
        expectingFailures('outage');
        await app.stop();
        await late.click('Vstoupit do fronty');
        await late.waitFor(warning, 10000);
        await app.start();
        expectingFailures(null);
        await late.waitFor(`document.querySelector('[data-connection-warning]').hidden`, 20000);
        if (await late.button('Vstoupit do fronty')) await late.click('Vstoupit do fronty');
        await late.see('Pozice ve frontě');
        expect(sql('select count(*) as n from queue_entries')[0].n === before + 1, 'vzniklo více lístků');
    });

    await step('chyba serveru 500: upozornění místo chybového okna, pak obnova', async () => {
        expectingFailures('broken database');
        await app.stop();
        await app.start({ DB_DATABASE: app.log + '.neexistuje/db.sqlite' });
        await waiter.waitFor(warning, 15000);
        expect(!(await waiter.js(`!!document.querySelector('#livewire-error, dialog[open]')`)), 'zobrazilo se chybové okno');
        await app.stop();
        await app.start();
        expectingFailures(null);
        await waiter.waitFor(`document.querySelector('[data-connection-warning]').hidden`, 20000);
        await waiter.see('B14');
    });

    await step('telefon offline: pruh, a po návratu aktuální stav', async () => {
        await waiter.offline(true);
        await waiter.see('Jste offline', 8000);
        await owner.goto(queuePath);
        await w1.goto(queuePath);
        await w1.click('Zavolat dalšího');
        await w1.toast('B14');
        expect(!(await waiter.has('Jste na řadě')), 'offline telefon se aktualizoval');
        await waiter.offline(false);
        await waiter.see('Jste na řadě', 20000);
        await waiter.gone('Jste offline');
    });

    await step('offline stránka PWA při nedostupném serveru', async () => {
        await waiter.goto(publicPath);
        await waiter.waitFor('navigator.serviceWorker.ready.then(() => !!navigator.serviceWorker.controller)', 15000);
        expectingFailures('outage');
        await app.stop();
        await waiter.send('Page.reload', {});
        await sleep(2500);
        const offlinePage = await waiter.js('document.body.innerText');
        await waiter.shot('pwa-offline');
        await app.start();
        expectingFailures(null);
        expect(/offline|připojen/i.test(offlinePage), `neočekávaný obsah: ${offlinePage.slice(0, 80)}`);
        await waiter.goto(publicPath);
        await waiter.see('Jste na řadě');
    });

    await step('vypršelá relace: lístek zůstane, správce je poslán na přihlášení', async () => {
        await owner.goto(queuePath);
        exec('delete from sessions');
        await owner.waitFor(`location.pathname === '/login'`, 20000);
        await waiter.goto(publicPath);
        await waiter.see('Jste na řadě');
        await owner.login(people.owner[1], NEW_PASSWORD);
        await admin.login('spravce@noq.example', PASSWORD);
        await w1.login(people.w1[1], NEW_PASSWORD);
        await w2.login(people.w2[1], NEW_PASSWORD);
        await lead.login(people.lead[1], NEW_PASSWORD);
    });

    // ------------------------------------------------------------------ access
    setGroup('oprávnění');
    const userPath = (email) => `/platform/users/${sql('select id from users where email = ?', email)[0].id}`;

    await step('odebrání role se projeví v už otevřené stránce vedoucího', async () => {
        await lead.goto(queuePath);
        await lead.see('Studijní oddělení');
        await admin.goto(`${queuePath}/access`);
        await admin.click('Odebrat', 'Viktor Vedoucí');
        await admin.reason('Změna směny');
        await lead.toast('nemáte oprávnění', 15000);
        await lead.goto(queuePath);
        await lead.see('403');
    });

    await step('deaktivace odhlásí běžící relaci a zablokuje přihlášení', async () => {
        await w2.goto('/dashboard');
        await admin.goto(userPath(people.w2[1]));
        await admin.click('Deaktivovat účet');
        await admin.reason('Ukončení spolupráce');
        await admin.see('Deaktivovaný');
        await w2.goto('/dashboard');
        expect(await w2.path() === '/login', 'deaktivovaný je stále uvnitř');
        await w2.login(people.w2[1], NEW_PASSWORD);
        await w2.see('přihlašovací údaje nejsou správné');
        await admin.click('Aktivovat účet');
        await w2.login(people.w2[1], NEW_PASSWORD);
        await w2.waitFor(`location.pathname === '/dashboard'`);
    });

    await step('reset hesla chce heslo správce a ukončí relaci', async () => {
        await lead.goto('/dashboard');
        await admin.goto(userPath(people.lead[1]));
        await admin.click('Resetovat heslo');
        await admin.confirm();
        await admin.see('Zadejte správné heslo svého účtu');
        await admin.fill('#currentPassword', PASSWORD);
        await admin.click('Resetovat heslo');
        await admin.confirm();
        const link = await shownLink();
        await lead.goto('/dashboard');
        expect(await lead.path() === '/login', 'stará relace běží dál');
        await lead.login(people.lead[1], NEW_PASSWORD);
        await lead.see('přihlašovací údaje nejsou správné');
        await choosePassword(lead, link, NEW_PASSWORD);
        await lead.login(people.lead[1], NEW_PASSWORD);
        await lead.waitFor(`location.pathname === '/dashboard'`);
    });

    await step('přidělení a odebrání superadmina', async () => {
        await admin.goto(userPath(people.lead[1]));
        await admin.fill('#currentPassword', PASSWORD);
        await admin.click('Přidělit superadmina');
        await admin.confirm();
        await admin.see('Superadministrátor');
        await admin.fill('#currentPassword', PASSWORD);
        await admin.click('Odebrat superadmina');
        await admin.reason('Změna odpovědné osoby');
        await admin.toast('bylo odebráno');
    });

    await step('delegovaná role z detailu účtu', async () => {
        await admin.goto(userPath(people.lead[1]));
        await admin.select('select[aria-label="Fronta"]', 'Studijní oddělení');
        await admin.select('select[aria-label="Role"]', 'Vedoucí operátor');
        await admin.click('Přidělit oprávnění');
        await admin.toast('Oprávnění bylo přiděleno');
    });

    await step('na vlastním účtu nejsou nebezpečná tlačítka; účet s historií nejde smazat', async () => {
        await admin.goto(userPath('spravce@noq.example'));
        for (const label of ['Deaktivovat účet', 'Odstranit účet', 'Odebrat superadmina']) {
            expect(!(await admin.button(label)), `vlastní účet nabízí „${label}“`);
        }
        await admin.goto(userPath(people.owner[1]));
        expect(!(await admin.button('Odstranit účet')), 'účet s historií nabízí odstranění');
    });

    // ---------------------------------------------------- strategy, lifecycle
    setGroup('provoz');

    await step('ruční výběr: bez pozice, volá se konkrétní lístek', async () => {
        await w1.goto(queuePath);
        await w1.click('Dostavil se');
        await w1.click('Dokončit');
        await owner.goto(`${queuePath}/settings`);
        await owner.see('Prefix a číslování se změní až od příštího běhu');
        await owner.select('#serviceStrategy', 'Obsluha vybírá lístek ručně');
        await owner.click('Uložit změny');
        await visitors[2].goto(publicPath);
        await visitors[2].click('Zpět na vstup').catch(() => {});
        await visitors[2].click('Vstoupit do fronty');
        await visitors[2].see('Pořadí určuje obsluha');
        await w1.goto(queuePath);
        expect(!(await w1.button('Zavolat dalšího')), 'FIFO tlačítko v ručním režimu');
        const label = await visitors[2].js(`document.querySelector('.display-4').textContent.trim()`);
        await w1.click('Zavolat', label);
        await visitors[2].see('Jste na řadě', 12000);
        await w1.click('Dostavil se');
        await w1.click('Dokončit');
    });

    await step('zavření běhu zruší čekající a řekne jim to', async () => {
        await owner.goto(queuePath);
        await owner.click('Zavřít');
        await owner.see('Zruší se');
        await owner.reason('Konec provozní doby');
        await owner.see('Zavřená');
        await visitors[1].see('Provoz fronty byl ukončen', 12000);
    });

    await step('historie běhů a lístků s filtry', async () => {
        await owner.goto(`${queuePath}/sessions`);
        await owner.select('select[aria-label="Filtr běhů"]', 'Aktivní');
        await owner.see('Žádný provozní běh');
        await owner.select('select[aria-label="Filtr běhů"]', 'Historické');
        await owner.click('Lístky');
        await owner.see('Ujel mi vlak');
        await owner.select('select[aria-label="Filtr podle stavu"]', 'Nepřišel');
        await owner.gone('Ujel mi vlak');
        await owner.see('B12');
        await owner.select('select[aria-label="Filtr podle stavu"]', 'Všechny stavy');
        await owner.fill('input[aria-label="Číslo lístku"]', '11');
        await owner.settle();
        await owner.gone('B12');
        await owner.shot('history');
    });

    await step('mimo provozní dobu nelze vstoupit', async () => {
        await owner.goto(`${queuePath}/settings`);
        const other = (isoWeekday() % 7) + 1;
        await owner.check(`#day-${other}`);
        await owner.click('Uložit změny');
        await owner.see('Mimo provozní dobu');
        await visitors[3].goto(publicPath);
        await visitors[3].click('Zpět na vstup').catch(() => {});
        await visitors[3].see('Mimo provozní dobu');
        await visitors[3].see('začne přijímat návštěvníky');
        expect(!(await visitors[3].button('Vstoupit do fronty')), 'vstup je nabízen');
    });

    await step('automatický provoz otevře a zavře běh sám', async () => {
        await owner.goto(`${queuePath}/settings`);
        const today = isoWeekday();
        await owner.check(`#day-${(today % 7) + 1}`, false);
        await owner.check(`#day-${today}`);
        await owner.fill(`input[wire\\:model="hours.${today}.from"]`, '00:00');
        await owner.fill(`input[wire\\:model="hours.${today}.to"]`, '23:59');
        await owner.check('#autoSession');
        // A run closed by hand is deliberately not reopened in the same window, so move history back.
        exec(`update queue_sessions set opened_at = datetime('now', '-3 days'), closed_at = datetime('now', '-3 days') where status = 'closed'`);
        await owner.click('Uložit změny');
        await owner.see('Otevřená', 12000);
        await owner.see('automaticky');
        exec(`update queue_opening_hours set closes_at = '00:01'`);
        exec(`update queue_sessions set opened_at = datetime(date('now'), '-1 day') where status = 'open'`);
        await visitors[3].goto(publicPath);
        await visitors[3].see('Mimo provozní dobu', 12000);
        await owner.goto(queuePath);
        await owner.see('Zavřená');
    });

    await step('jednorázová fronta: před začátkem a po konci', async () => {
        await owner.goto('/dashboard');
        await owner.click('Nová fronta');
        await owner.fill('#createQueueName', 'Den otevřených dveří');
        await owner.click('Vytvořit frontu');
        await owner.waitFor(`/^\\/queues\\/\\d+$/.test(location.pathname)`);
        const path = await owner.path();
        const link = new URL(await owner.js(`document.querySelector('input[aria-label="Veřejný odkaz"]').value`)).pathname;
        await owner.goto(`${path}/settings`);
        await owner.select('#operationMode', 'Jednorázový provoz');
        await owner.fill('#startsAt', prague(60 * 24));
        await owner.fill('#endsAt', prague(60 * 30));
        await owner.click('Uložit změny');
        await visitors[3].goto(link);
        await visitors[3].see('začne přijímat návštěvníky');
        await owner.goto(`${path}/settings`);
        await owner.fill('#startsAt', prague(-120));
        await owner.fill('#endsAt', prague(-60));
        await owner.click('Uložit změny');
        await visitors[3].goto(link);
        await visitors[3].see('Provoz této fronty už skončil');
        await owner.goto(path);
        await owner.click('Otevřít frontu');
        await owner.toast('už skončil');
    });

    await step('nepoužitou frontu lze trvale odstranit, použitou ne', async () => {
        await owner.goto('/dashboard');
        await owner.click('Den otevřených dveří');
        await owner.click('Nastavení');
        await owner.click('Trvale odstranit');
        await owner.reason('Vytvořeno omylem');
        await owner.waitFor(`location.pathname === '/dashboard'`);
        await owner.gone('Den otevřených dveří');
        await owner.goto(`${queuePath}/settings`);
        expect(!(await owner.button('Trvale odstranit')), 'fronta s historií nabízí smazání');
    });

    await step('archivace a obnova', async () => {
        await owner.click('Archivovat frontu');
        await owner.reason('Akce skončila');
        await owner.see('Fronta je archivovaná');
        expect(!(await owner.button('Uložit změny')), 'archivovanou lze ukládat');
        await owner.goto(`${queuePath}/service-points`);
        expect(!(await owner.button('Přidat místo')) && !(await owner.button('Upravit')), 'archivovaná nabízí úpravy míst');
        await visitors[3].goto(publicPath);
        await visitors[3].see('Tato fronta už byla ukončena');
        await owner.goto('/dashboard');
        await owner.gone('Studijní oddělení');
        await owner.select('select[aria-label="Filtr podle stavu"]', 'Archivované');
        await owner.see('Studijní oddělení');
        await owner.click('Spravovat');
        await owner.click('Obnovit z archivu');
        await owner.see('Uložit změny');
    });

    await step('převod vlastnictví', async () => {
        await owner.fill('input[aria-label="E-mail nového vlastníka"]', people.w1[1]);
        await owner.click('Převést vlastnictví');
        await owner.reason('Změna odpovědné osoby');
        await owner.waitFor(`location.pathname === '/dashboard'`);
        await owner.gone('Studijní oddělení');
        await w1.goto(`${queuePath}/settings`);
        await w1.see('Základní údaje');
    });

    await step('záznamy obsahují důvody', async () => {
        await admin.goto('/audit-log');
        for (const text of ['Akce skončila', 'Změna odpovědné osoby', 'Ukončení spolupráce', 'Přestávka na oběd', 'Vytvořeno omylem']) {
            await admin.see(text);
        }
        await admin.shot('audit-log');
    });

    await step('odhlášení', async () => {
        await admin.logout();
        await admin.goto('/dashboard');
        expect(await admin.path() === '/login', 'dashboard po odhlášení dostupný');
    });

    // ----------------------------------------------------------- organizations
    setGroup('organizace');
    const second = await Actor.create('org2-admin', app);
    let secondPath;

    await step('platforma založí druhou organizaci a pozve jejího správce', async () => {
        await admin.goto('/dashboard');
        if (await admin.path() === '/login') await admin.login('spravce@noq.example', PASSWORD);
        await admin.waitFor(`location.pathname === '/dashboard'`);
        await admin.goto('/platform');
        await admin.see('Výchozí organizace');
        await admin.fill('input[aria-label="Název organizace"]', 'Druhá firma');
        await admin.click('Založit');
        await admin.waitFor(`location.pathname.startsWith('/platform/organizations/')`);
        secondPath = await admin.path();
        await admin.fill('input[aria-label="Jméno správce"]', 'Nora Nová');
        await admin.fill('input[aria-label="E-mail správce"]', 'nora@druha.example');
        await admin.click('Přidat správce');
        await choosePassword(second, await shownLink(), NEW_PASSWORD);
        await second.login('nora@druha.example', NEW_PASSWORD);
        await second.waitFor(`location.pathname === '/dashboard'`);
    });

    await step('správce druhé organizace nevidí nic z první', async () => {
        await second.see('Druhá firma');
        await second.gone('Studijní oddělení');
        const status = (path) => second.js(`fetch(${JSON.stringify(path)}, { redirect: 'manual' }).then((r) => r.status)`);
        expect(await status(queuePath) === 404, 'cizí fronta není 404');
        expect(await status(`${queuePath}/access`) === 404, 'cizí přístupy nejsou 404');
        expect(await status('/platform') === 403, '/platform není 403');
        await second.goto('/organization/members');
        await second.see('nora@druha.example');
        await second.gone(people.owner[1]);
        await second.goto('/audit-log');
        await second.gone('Studijní oddělení');
    });

    await step('vstup správce platformy je viditelný a zapsaný', async () => {
        await admin.goto(secondPath);
        await admin.click('Vstoupit do organizace');
        await admin.reason('Řešení technické závady');
        await admin.waitFor(`location.pathname === '/dashboard'`);
        await admin.see('Jako správce platformy pracujete v organizaci Druhá firma');
        await admin.gone('Studijní oddělení');
        await admin.click('Ukončit podporu');
        await admin.waitFor(`location.pathname === '/platform'`);
        await second.goto('/audit-log');
        await second.see('Vstup správce platformy');
    });

    await step('člen dvou organizací mezi nimi přepíná', async () => {
        await admin.goto(secondPath);
        await admin.fill('input[aria-label="E-mail správce"]', 'spravce@noq.example');
        await admin.click('Přidat správce');
        await admin.see('je správcem organizace');
        await admin.goto('/dashboard');
        await admin.click('Přepnout organizaci');
        await admin.click('Druhá firma');
        await admin.waitFor(`document.querySelector('[aria-label="Přepnout organizaci"]')?.textContent.trim() === 'Druhá firma'`);
        await admin.gone('Studijní oddělení');
    });

    await step('pozastavená organizace to řekne návštěvníkům a po obnovení funguje', async () => {
        await admin.goto('/platform');
        await admin.click('Výchozí organizace');
        await admin.waitFor(`location.pathname.startsWith('/platform/organizations/')`);
        await admin.click('Pozastavit');
        await admin.reason('Technická údržba');
        await admin.see('Pozastavená');
        const visitor = await Actor.create('visitor-suspended', app, { width: 390, height: 844 });
        await visitor.goto(publicPath);
        await visitor.see('Provoz této organizace je dočasně pozastavený');
        await admin.click('Aktivovat');
        await admin.see('Aktivní');
        await visitor.goto(publicPath);
        await visitor.gone('Provoz této organizace je dočasně pozastavený');
    });

    await app.stop();

    // -------------------------------------------------------------------- demo
    // ---------------------------------------------------------------- password
    setGroup('obnova hesla');
    // A local instance may "send" through the log mailer, which stands in for a mailbox here.
    const mail = instance('local', 8125, { MAIL_MAILER: 'log' });
    mail.artisan('migrate', '--force');
    const invitation = new URL(mail.artisan('noq:create-user', 'zapomnetlivy@noq.example', 'Zdena Zapomětlivá', '--link').match(/https?:\/\/\S+/)[0]).pathname;
    await mail.start();
    const forgetful = await Actor.create('forgetful', mail);
    const setPassword = async (path, password) => {
        await forgetful.goto(path);
        await forgetful.fill('#password', password);
        await forgetful.fill('#password_confirmation', password);
        await forgetful.js(`document.querySelector('#password').form.querySelector('button[type=submit]').click()`);
        await forgetful.waitFor(`location.pathname === '/login'`);
    };

    await step('zapomenuté heslo: e-mail odejde po odpovědi a odkaz z něj funguje', async () => {
        await setPassword(invitation, PASSWORD);
        mail.artisan('noq:super-admin', 'zapomnetlivy@noq.example'); // completes the installation
        await forgetful.goto('/login');
        await forgetful.click('Zapomněli jste heslo?');
        await forgetful.fill('#email', 'zapomnetlivy@noq.example');
        await forgetful.click('Poslat odkaz');
        await forgetful.see('poslali jsme na ni odkaz');

        let link;
        for (let i = 0; i < 50 && !link; i++) {
            await sleep(200);
            link = readFileSync(mail.log, 'utf8').replace(/=\r?\n/g, '').match(/\/reset-password\/\d+\/[a-f0-9]{64}/)?.[0];
        }
        expect(link, 'e-mail s odkazem se neobjevil');
        await setPassword(link, NEW_PASSWORD);
        await forgetful.login('zapomnetlivy@noq.example', NEW_PASSWORD);
        await forgetful.waitFor(`location.pathname === '/dashboard'`);
    });

    setGroup('demo');
    const demo = instance('demo', 8124, { NOQ_DEMO_RESET_ENABLED: 'true', NOQ_DEMO_PASSWORD: PASSWORD });
    demo.artisan('migrate', '--force');
    demo.artisan('noq:demo-reset', '--initialize');
    await demo.start();
    const guest = await Actor.create('demo-guest', demo);

    await step('upozornění a přihlášení do každé role jedním kliknutím', async () => {
        for (const role of ['owner', 'supervisor', 'worker', 'admin']) {
            await guest.goto('/login');
            await guest.see('veřejná demonstrační instance');
            await guest.js(`document.querySelector('form[action$="/demo/login/${role}"] button').click()`);
            await guest.waitFor(`location.pathname === '/dashboard'`);
            await guest.see('Studijní oddělení');
            if (role !== 'admin') await guest.logout();
        }
    });

    await step('demo účty nelze měnit', async () => {
        await guest.goto('/platform/users');
        await guest.click('Spravovat', 'Demo vlastník fronty');
        await guest.see('Demonstrační účet nelze měnit');
        for (const label of ['Uložit', 'Resetovat heslo', 'Deaktivovat účet', 'Odstranit účet']) {
            expect(!(await guest.button(label)), `nabízí „${label}“`);
        }
        await guest.craft('"userId"', 'deactivate', 'pokus');
        await guest.toast('nelze v demu měnit');
        await guest.goto('/account/password');
        await guest.see('nelze v demu změnit');
    });

    await step('reset za běhu: data se obnoví, relace skončí, veřejný odkaz platí', async () => {
        const visitor = await Actor.create('demo-visitor', demo, { width: 390, height: 844 });
        await visitor.goto('/q/01JD0000000000000000000001');
        await visitor.click('Vstoupit do fronty');
        await visitor.see('Pozice ve frontě');
        await guest.goto('/dashboard');
        demo.artisan('noq:demo-reset');
        await visitor.see('Vstoupit do fronty', 20000);
        await guest.goto('/dashboard');
        expect(await guest.path() === '/login', 'stará relace po resetu platí');
        await guest.js(`document.querySelector('form[action$="/demo/login/admin"] button').click()`);
        await guest.waitFor(`location.pathname === '/dashboard'`);
    });

    await demo.stop();
}
