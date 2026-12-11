# Lokální vývoj

Z kořene projektu spusťte jeden příkaz:

```sh
composer dev
```

Stejně funguje `npm run dev`. Oba příkazy spouštějí společnou sestavu:

- PHP aplikaci na `http://localhost:8000`;
- Laravel Reverb na portu z `REVERB_SERVER_PORT` (v `.env.example` je `6001`);
- zpracování úloh přes `queue:listen`, které při vývoji načítá změny PHP kódu;
- Vite pro frontend a automatické obnovení (výchozí port `5173`).

Před startem se vyčistí cache Laravel konfigurace, aby se použily aktuální hodnoty
z `.env`. Logy jsou společně v terminálu s názvy `server`, `reverb`, `queue`, `vite`.
`Ctrl+C` ukončí celou sestavu. Pokud některá služba skončí nebo nenastartuje,
ukončí se i ostatní; aplikace tak nezůstane běžet bez potřebné služby.
PHP a Vite při obsazeném portu nepřecházejí potichu na jiný port.

Nejprve ukončete případné staré samostatné procesy `php artisan serve` nebo Vite,
jinak jejich porty budou obsazené. `php artisan serve` samotné nadále spouští jen
PHP server; pro celý projekt používejte `composer dev` nebo `npm run dev`.
Samostatný frontend lze spustit přes `npm run dev:vite`.

## Předpoklady

Potřebujete nainstalované PHP/Composer a Node.js/npm, závislosti z `composer install`
a `npm ci`, připravený `.env`, `APP_KEY` a databázové migrace. Databáze nastavená
v `.env` musí být dostupná; pokud používáte MySQL/MariaDB z XAMPPu, zapněte ji
v XAMPPu. Databázi tento příkaz nespravuje ani nevytváří.

Pro lokální vývoj ponechte v `.env` SQLite a `NOQ_INSTANCE=local`. Po stažení
změn spusťte `php artisan migrate`.

## Kontroly

```sh
composer test            # Pint, PHPStan, PHPUnit
npm run test:pwa
npm run build && node tests/browser/e2e.mjs   # průchod v Chromu (HEADED=1 pro okno)
```

Souběh na skutečném serveru (databáze se **smaže**, v názvu musí mít `concurrency`):

```sh
DB_CONNECTION=mariadb DB_DATABASE=noq_concurrency CACHE_STORE=array php tests/concurrency/run.php
```

## Organizace při vývoji

Dotazy na data front vždy omezujte organizací, viz *Pravidla pro vývoj* v
[multi-tenancy.md](multi-tenancy.md). Testovací factory dávají vše do jedné výchozí organizace;
pro izolaci použijte `User::factory()->in($organizace)` nebo `tests/Feature/Tenancy/TenancyTestCase`.

## Reverb

Reverb je nepovinný: stránky se obnovují pollingem a bez `VITE_REVERB_APP_KEY` se
frontend k websocketu nepřipojuje. `.env.example` obsahuje lokální příklad konfigurace. Pro HTTP localhost:

```dotenv
REVERB_HOST=localhost
REVERB_PORT=6001
REVERB_SCHEME=http
REVERB_SERVER_HOST=127.0.0.1
REVERB_SERVER_PORT=6001
```

`REVERB_APP_ID`, `REVERB_APP_KEY` a `REVERB_APP_SECRET` musí být vyplněné.
Frontend používá odpovídající `VITE_REVERB_*` proměnné. Po změně `.env` restartujte
celý `composer dev`, aby nové nastavení převzal Laravel, Reverb i Vite.
V produkci se veřejná adresa Reverb serveru nastavuje podle HTTPS/WSS proxy.

Port 8080 může být ve Windows rezervovaný systémem (například po instalaci
virtualizačních nástrojů). Projekt proto pro místní vývoj používá port 6001.
Při změně lokálního portu nastavte shodně `REVERB_PORT` i `REVERB_SERVER_PORT`.

Při přechodu prohlížeče offline se Echo odpojí a při návratu online se znovu připojí.
Pokud server neběží nebo je síť nedostupná, prohlížeč může stále zobrazit chybu
právě probíhajícího WebSocket připojení. PWA a offline stránka fungují samostatně.

Podklady: https://laravel.com/docs/13.x/reverb

## První spuštění bez SSH

Před nasazením připravte databázi pomocí migrací. U SQLite lze migrace
provést lokálně a nahrát prázdnou migrovanou databázi mimo veřejný adresář.
Nepoužívejte demonstrační seeder na veřejném serveru.

V neveřejném serverovém `.env` nastavte:

```dotenv
NOQ_FIRST_SETUP_EMAIL=
NOQ_FIRST_SETUP_TOKEN=
```

Vyplňte povolený e-mail a náhodný instalační klíč (nejméně 32 znaků;
doporučeno 64 hex znaků z kryptografického generátoru, například
`php -r "echo bin2hex(random_bytes(32));"` spuštěné lokálně).
Neukládejte skutečné hodnoty do Gitu ani do veřejné dokumentace.
Při změně konfigurace nesmí být na serveru zastaralá cache konfigurace.
Použijte HTTPS a document root směřující výhradně do `public/`.

Otevřete `/first-setup`, vyplňte povolený e-mail, klíč, jméno a heslo.
Po úspěšném vytvoření superadministrátora je instalace trvale uzavřena
v tabulce `installation_state`; další otevření stránky i pokusy o použití původní Livewire komponenty vracejí 404.
Odstranění účtu ani změna konfigurace instalaci znovu neotevírá.
Stejně ji uzavírá přidělení superadministrátorských práv pomocí CLI.
Instalační klíč lze následně z prostředí odstranit. Běžná registrace
zůstává vypnutá. Formulář používá Livewire 4; stránka neprovádí databázové migrace.

Dokud instalace není dokončena, úvodní a přihlašovací stránka zobrazují
neutrální upozornění pro návštěvníky bez instalačního odkazu nebo údajů.
Přihlašovací formulář se před dokončením nezobrazuje a server odmítá
přímé přihlašovací požadavky (HTTP 503). Po dokončení upozornění zmizí
a přihlašování je dostupné.
