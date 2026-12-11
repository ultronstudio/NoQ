# Nasazení NoQ

Jedna zdrojová základna, tři nezávislá prostředí. Liší se jen konfigurací a databází.

| | staging | demo | produkce |
|---|---|---|---|
| Doména | staging.noq.petrvurm.cz | demo.noq.petrvurm.cz | noq.petrvurm.cz |
| `NOQ_INSTANCE` | `staging` | `demo` | `production` |
| Databáze | MySQL/MariaDB | MySQL/MariaDB | PostgreSQL |
| Větev | `develop` | `main` | tag `v*`, ručně |
| Reset dat | ne | ano (24 h) | ne |
| Indexace | ne | ne | ano |
| Šablona `.env` | `deploy/env.staging.example` | `deploy/env.demo.example` | `deploy/env.production.example` |

Lokální vývoj používá SQLite a `NOQ_INSTANCE=local` (viz [development.md](development.md)).

`NOQ_INSTANCE` je nezávislý na `APP_ENV` (všechna veřejná prostředí běží s `APP_ENV=production`).
Chybějící nebo neznámá hodnota se chová jako produkce bez indexace: žádné demo účty, reset ani ukázková data.
Pro `staging`, `demo` a `production` je `APP_DEBUG` vynuceně vypnutý.

Každé prostředí má vlastní `.env`, `APP_KEY`, databázi i databázového uživatele, `SESSION_COOKIE`,
`CACHE_PREFIX`, `storage/` (relace, cache, logy) a zálohy. `SESSION_DOMAIN` nechte `null`,
aby se cookies nesdílely mezi subdoménami.

## Požadavky na hosting

- PHP 8.3 nebo novější s rozšířeními `ctype curl dom fileinfo filter hash mbstring openssl pdo session tokenizer xml`
  a `pdo_mysql` (staging, demo) nebo `pdo_pgsql` (produkce).
- MySQL 8 / MariaDB 10.4+ nebo PostgreSQL 14+.
- Document root **výhradně** na adresář `public/`. Po nasazení ověřte, že `https://…/.env` vrací 404.
- HTTPS certifikát.
- Zápis do `storage/` a `bootstrap/cache/`.
- Cron (doporučeno): `* * * * * cd /cesta/current && php artisan schedule:run >/dev/null 2>&1`.
  Bez cronu se propadlé přivolání i automatické otevírání vyhodnotí při návštěvě stránky;
  **demo reset ale cron vyžaduje**.
- Websocket server ani worker front úloh potřeba nejsou (stránky se obnovují pollingem).
- Composer a Node.js na serveru potřeba nejsou, artefakt je obsahuje sestavené.

## DNS

Doména `petrvurm.cz` používá jmenné servery Cloudflare. Pro každé prostředí přidejte záznam
`A` (nebo `CNAME`) `staging.noq`, `demo.noq`, `noq` směřující na PHP hosting. Hlavní web na
`petrvurm.cz` tím nijak neměníte. Pokud necháte zapnutou Cloudflare proxy, nastavte režim TLS
„Full (strict)“ a v `.env` `NOQ_TRUSTED_PROXIES=*` (jen když server nepřijímá spojení mimo proxy).

## Sestavení artefaktu

```sh
scripts/build-release.sh          # dist/noq-<verze>.tar.gz
```

Na Windows v Git Bash: `COMPOSER_BIN="php C:/php/composer.phar" scripts/build-release.sh`.
Skript pracuje v dočasném adresáři, přibalí produkční závislosti a sestavené assety, zapíše
`build.json` (verze, commit, čas) a spustí `scripts/verify-release.sh`.

## První nasazení se SSH

Adresářová struktura na serveru:

```
/srv/noq-staging/
  shared/.env          ručně vytvořený podle šablony
  shared/storage/      vytvoří se automaticky
  shared/backups/      zálohy před migracemi
  releases/<čas>/
  current -> releases/<čas>     document root: current/public
```

1. Vytvořte databázi a uživatele jen pro toto prostředí.
2. Zkopírujte šablonu do `shared/.env`, doplňte `APP_KEY` (`php artisan key:generate --show`),
   přístupy k databázi, `NOQ_FIRST_SETUP_EMAIL` a `NOQ_FIRST_SETUP_TOKEN` (alespoň 32 znaků,
   např. `php -r "echo bin2hex(random_bytes(32));"`).
3. Nahrajte artefakt a `scripts/deploy.sh` a spusťte `bash deploy.sh /srv/noq-staging noq-<verze>.tar.gz`.
4. Otevřete `/first-setup` a vytvořte superadministrátora.
5. Staging: `php artisan noq:sample-data` (jednou; vypíše dočasná hesla ukázkových účtů).
6. Demo: místo kroků 4 a 5 jen `php artisan noq:demo-reset --initialize`.
7. Nastavte e-maily (viz [E-maily](#e-maily-pozvánky-a-obnova-hesla)).

`deploy.sh` zamkne souběžné nasazení, zapne režim údržby, zálohuje databázi
(`mysqldump` / `pg_dump` musí být v `PATH`), provede migrace, sestaví cache, atomicky přepne
`current`, ověří `/up` a že `/version.json` hlásí nasazený commit. Při chybě se vrátí na
předchozí verzi. Nikdy nespouští seedery ani nemaže data.

## Hosting bez SSH

Možné, ale s omezeními: rozbalený artefakt nahrajte přes SFTP/FTPS (včetně `vendor/` a
`public/build/`), `.env` vytvořte na serveru. Migrace a příkazy `noq:*` je pak nutné spouštět
z vlastního počítače proti vzdálené databázi (hosting musí povolit vzdálené připojení), nebo
databázi připravit lokálně a importovat. Aplikace záměrně nemá žádnou webovou adresu, která by
migrace spouštěla. Před nasazením nové verze si databázi sami zazálohujte.

## Automatické nasazení (GitHub Actions)

`.github/workflows/deploy.yml`: push do `develop` nasadí staging, push do `main` demo. Nasazení
proběhne jen po úspěšných testech (`tests.yml`) a jen když má prostředí zapnuté `DEPLOY_ENABLED`.
Produkce se nasazuje pouze ručně (*Run workflow*) z tagu, s potvrzením `nasadit-produkci`.

V repozitáři vytvořte GitHub Environments `staging`, `demo`, `production`
(u `production` navíc *Required reviewers*) a v každém nastavte:

| Typ | Název | Význam |
|---|---|---|
| Secret | `SSH_HOST`, `SSH_USER` | server a uživatel s právem zápisu jen do své složky |
| Secret | `SSH_PRIVATE_KEY` | klíč určený jen pro nasazení tohoto prostředí |
| Secret | `SSH_KNOWN_HOSTS` | výstup `ssh-keyscan <host>` ověřený proti serveru |
| Variable | `DEPLOY_ENABLED` | `true` zapíná nasazování |
| Variable | `DEPLOY_PATH` | např. `/srv/noq-staging` |
| Variable | `SSH_PORT`, `PHP_BINARY` | nepovinné (`22`, `php`) |

Větev `develop` zatím neexistuje, vytvořte ji z `main` po sloučení této práce.

## Návrat k předchozí verzi

```sh
bash deploy.sh /srv/noq-staging --rollback
```

Vrací jen kód. Schéma databáze se nevrací; pokud by to bylo potřeba, obnovte zálohu
ze `shared/backups/`.

## E-maily, pozvánky a obnova hesla

Účty nemají hesla přidělená správcem. Nový uživatel dostane **pozvánku** a heslo si nastaví sám;
zapomenuté heslo si obnoví odkazem *Zapomněli jste heslo?*.

| | pozvánka | obnova hesla |
|---|---|---|
| Platnost | `NOQ_INVITATION_EXPIRE_HOURS` (24 h) | `NOQ_PASSWORD_RESET_EXPIRE_MINUTES` (60 min) |
| Token v databázi (jen hash) | `invitation_tokens` | `password_reset_tokens` |
| Použití | jednou | jednou |

**SMTP** nastavte standardními proměnnými Laravelu (`MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT`,
`MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`). Funguje i jiný transport Laravelu
(`sendmail`, `ses`, `postmark`, `resend`; poslední tři vyžadují příslušný Composer balíček).
Odkazy se skládají výhradně z `APP_URL`, proto musí být správně. E-maily se posílají hned
(bez fronty úloh), aby se token nikdy neuložil do databáze.

**Bez SMTP** nechte `MAIL_MAILER=array`. Aplikace nic neposílá a správce odkaz zkopíruje
a předá majiteli účtu sám. Mimo `NOQ_INSTANCE=local` se transport `log`, `array` ani složený
transport obsahující log nikdy nepoužije, aby odkazy neskončily v logu. Starší instalace
s `MAIL_MAILER=log` se tedy chovají jako instalace bez SMTP.

Správce vidí u účtu stav posledního e-mailu (odesláno / selhalo / neodesílá se) a může ho
zopakovat. „Odesláno“ znamená, že zprávu převzal poštovní server, ne že dorazila do schránky.

**Nouzová obnova** (potřebuje přístup na server, funguje bez SMTP):

```sh
php artisan noq:reset-password <e-mail> [--activate]          # dočasné heslo, nutná změna po přihlášení
php artisan noq:reset-password <e-mail> --link [--activate]   # jednorázový odkaz
```

## Testovací účty pro vyučující a oponenta (staging)

V administraci *Uživatelé → Nový účet*, nebo `php artisan noq:create-user ucitel@example.cz "Jméno" [--link]`.
Účet čeká na aktivaci; pokud e-mail nelze odeslat, zobrazí se jednorázový odkaz. Práva k frontám
přidělte na detailu účtu.

## Demo

- Účty definuje `App\Support\Demo\DemoAccounts`, heslo se povinně nastaví v `NOQ_DEMO_PASSWORD`; přihlašovací stránka
  nabízí přihlášení jedním kliknutím.
- Demo účty nelze měnit, deaktivovat ani smazat, nelze přidělit superadmina, e-maily se
  neodesílají a počty účtů, front, míst, běhů a lístků jsou omezené (`config/noq.php`).
- Reset: `php artisan noq:demo-reset`; plánovač ho spouští po `NOQ_DEMO_RESET_HOURS` hodinách.
  Proběhne jen když je `NOQ_INSTANCE=demo`, `NOQ_DEMO_RESET_ENABLED=true`, databáze byla založena
  příkazem `--initialize` nad prázdnou databází, aplikace není v údržbě, nečekají migrace a jiný
  reset neběží. Maže jen řádky v jedné transakci; veřejné odkazy ukázkových front zůstávají stejné.

## Monitorování a zálohy

`/up` (dostupnost), `/version.json` (nasazená verze), logy v `shared/storage/logs/` (denní rotace).
Pravidelné zálohy databáze mimo nasazení nastavte cronem:
`php scripts/backup-database.php /srv/noq-production/shared/backups`.

## Více organizací

Jedna instalace obslouží více organizací; aktualizace se týká všech najednou a zálohy jsou
společné. Správa, oprávnění, založení pilotní organizace a **upozornění k rollbacku** jsou v
[multi-tenancy.md](multi-tenancy.md). Aktualizace z verze s jednou organizací vytvoří *Výchozí
organizaci* a nic nemaže; `deploy.sh` před migrací zálohuje databázi.

## Provozní pravidla

- Fronta s automatickým provozem otevírá a zavírá běh podle zadané doby ve svém časovém pásmu.
- Přivolat lze jen k aktivnímu místu s pracovníkem. Kdo chce odbavovat sám, přidělí se
  k jednomu místu jako pracovník; jeden člověk smí být jen na jednom.
- Zrušení, pozastavení, deaktivace, archivace a mazání vyžadují důvod (záložka *Záznamy*,
  historie lístků).
- Přivolaný návštěvník má 5 minut; obsluha ho smí označit jako „Nepřišel“ po 4 minutách
  (`config/noq.php`, `no_show`).
- MySQL/MariaDB se připojuje s izolací `READ COMMITTED`; SQLite používá transakce `IMMEDIATE`.
