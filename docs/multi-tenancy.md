# Více organizací (multi-tenancy)

Jedna instalace, jedna databáze, jedna verze aplikace, více nezávislých organizací. Nasazení
aktualizuje všechny najednou. Prostředí (staging, demo, produkce) zůstávají oddělená, nic
nesdílejí.

## Hierarchie

```
Platforma NoQ
└── Organizace
    ├── Členství (uživatel + role v této organizaci)
    └── Fronty
        ├── Provozní běhy ── Pořadové lístky ── Historie stavů
        ├── Obslužná místa
        ├── Provozní doba
        └── Delegované role
```

## Data a vlastnictví

| Tabulka | Účel |
|---|---|
| `organizations` | `public_id` (ULID), název, unikátní `slug`, stav, kontakty, časové pásmo, jazyk, konec pilotu, barva, `settings` |
| `organization_logos` | logo (PNG/JPEG/WebP do 200 kB) uložené v databázi, takže je v záloze |
| `organization_user` | členství: `organization_id`, `user_id`, `role` (`admin`, `member`) |
| `virtual_queues.organization_id` | jediné místo, kde je vlastník front; `NOT NULL` + cizí klíč |
| `audit_logs.organization_id`, `is_platform` | komu záznam patří |

Běhy, místa, lístky, historie, provozní doba a delegované role patří organizaci **přes svou
frontu**; identifikátor se u nich neopakuje. Frontu nelze přesunout (hlídá model). Účet je
globální s jedinečným e-mailem a může být členem více organizací.

## Izolace

Rozhoduje se na jednom místě (`App\Support\Tenancy\Tenancy`) a ověřuje se **při každém požadavku**,
včetně každého požadavku Livewire.

- **Fail closed:** bez platné organizace nejsou žádná data. `VirtualQueue::inOrganization(null)`
  nevrací nic, nikoli všechno.
- Policies vyžadují přístup k organizaci objektu. Vlastnictví fronty ani delegovaná role bez
  členství neznamenají nic.
- Cizí fronta, běh nebo uživatel odpovídají **404**, aby nešlo zjistit, že existují.
- Adresy administrace organizace neobsahují identifikátor organizace, není co podvrhnout.
  Relace si pamatuje jen volbu, která se vždy porovná s členstvím.
- Komponenty Livewire si organizaci zamknou při načtení (`#[Locked]`). Přepnutí v jiné záložce
  tedy nezmění, kam stará stránka zapisuje.
- Vyhledávání uživatelů při přidělování rolí a převodu fronty vidí jen členy organizace a na
  cizí i neexistující adresu odpovídá stejně.
- Pravidlo „jeden člověk nejvýše na jednom místě“ platí v rámci organizace.
- Plánované úlohy zpracovávají organizace po jedné a zastavené přeskakují.

Aplikace nemá API, exporty, frontu úloh ani cache s daty organizací. Až přibydou, musí být
omezené organizací stejně jako výše.

### Pravidla pro vývoj

1. Seznam front nebo čehokoli pod nimi vždy začíná `->inOrganization($id)`.
2. Objekt načtený podle id z požadavku projde policy, než se s ním cokoli stane.
3. Identifikátor organizace v komponentě je `#[Locked]` a ověřuje se v každé akci i `render()`.
4. `AuditLog::record()` vyžaduje organizaci (`null` = událost platformy).
5. Nová funkce potřebuje test se dvěma organizacemi (`tests/Feature/Tenancy/TenancyTestCase`).

## Oprávnění

| Kdo | Jak je určen | Smí |
|---|---|---|
| Správce platformy | `users.is_super_admin` | organizace, jejich stav a pilot, účty, záznamy platformy, vstup do organizace |
| Správce organizace | členství `admin` | uživatele a pozvánky své organizace, všechny její fronty, role, nastavení, záznamy |
| Člen | členství `member` | zakládat fronty a pracovat podle vlastnictví a delegovaných rolí |
| Vlastník fronty | `virtual_queues.user_id` | vše ve své frontě |
| Vedoucí operátor | `role_assignments` | řízení fronty a pracovníků (jmenuje ho jen správce organizace) |
| Pracovník přepážky | `role_assignments` | odbavování u svého místa |
| Návštěvník | cookie s tokenem | svůj lístek ve veřejné frontě |

Správce platformy **nemá** přístup k datům organizace jen proto, že je správce. Buď je jejím
členem, nebo do ní **vstoupí** (s důvodem). Po celou dobu vidí červený pruh, vstup i odchod se
zapíší do záznamů organizace i platformy a jeho akce nesou „(správce platformy)“. Nevydává se za
žádného zaměstnance.

### Účet versus členství

Správce organizace spravuje **členství**, ne účet: jméno, e-mail, deaktivaci a smazání má jen
platforma. Odebrání z organizace účet ani jiná členství nezruší; fronty odebraného převezme
správce.

Protože účet může patřit do více firem, platí navíc:

- Zobrazit odkaz, zneplatnit pozvánku nebo vynutit reset smí správce organizace jen u účtu,
  který patří **pouze** do jeho organizace a není správcem platformy. Jinak by tím převzal přístup
  do cizí firmy. Obyčejný odkaz pro obnovu e-mailem poslat smí.
- Existující aktivní účet smí přidat jen tehdy, když má **ověřený e-mail** (heslo někdy nastavil
  přes odkaz doručený pouze e-mailem). Jinak by heslo mohl znát někdo jiný. Uživatel si e-mail
  ověří přes *Zapomněli jste heslo?*, nebo ho přidá správce platformy.
- Odkaz, který někdo viděl, přestane platit, když se účet přidá do další organizace.
- Posledního funkčního správce organizace nelze odebrat ani degradovat.

## Životní cyklus organizace

| Stav | Členové | Veřejné fronty | Data |
|---|---|---|---|
| Aktivní | pracují | přijímají návštěvníky | |
| Pozastavená | bez přístupu | hlásí pozastavení, vstup nelze | beze změny |
| Archivovaná | bez přístupu | hlásí ukončení | beze změny |

Při zastavení se rozpracovaná obsluha dokončí a přivolání zruší (se záznamem v historii lístku).
Pozastavení běhy pozastaví a čekající lístky ponechá, archivace běhy uzavře a čekající zruší.
Organizace se nikdy nemažou.

**Konec pilotního provozu** (`pilot_ends_at`, včetně zadaného dne v pásmu organizace) organizaci
sám pozastaví: plánovač, a bez cronu první návštěva veřejné stránky. Přístup končí přesně v daný
čas i předtím. Pro obnovení nejdřív prodlužte datum.

## Adresy

| Adresa | Co |
|---|---|
| `/q/{public_id}` | veřejná fronta; **stávající odkazy a QR kódy se nemění** |
| `/o/{public_id organizace}/logo` | logo; prefix `/o/` je rezervovaný pro veřejné stránky organizací |
| `/dashboard`, `/organization/*`, `/audit-log` | administrace aktuální organizace |
| `/platform/*` (zkratka `/admin`) | správa platformy (účty se přesunuly z `/users` na `/platform/users`) |

Subdomény ani vlastní domény nejsou potřeba ani podporované. Budoucí akce, informační obrazovky,
statistiky, volitelné funkce (`organizations.settings`) i evidence pracovní doby musí patřit
konkrétní organizaci.

## Založení pilotní organizace

1. *Platforma → Organizace → Nová organizace*: název.
2. Na detailu doplňte kontakt, časové pásmo, případně barvu a logo, a **Pilotní provoz do**.
3. *Správci organizace*: jméno a e-mail. Správce dostane pozvánku; bez SMTP se zobrazí odkaz,
   který mu bezpečně předejte.
4. Správce si nastaví heslo, v *Uživatelé* pozve zaměstnance a založí fronty.
5. Z příkazové řádky lze účet přidat i takto:
   `php artisan noq:create-user <e-mail> "Jméno" --organization=<slug> [--admin]`.

## Migrace existující instalace

Migrace `2026_12_12_000001_add_organizations`:

- vytvoří organizaci **Výchozí organizace** (`default`), jen pokud už existují účty;
- všechny účty (i deaktivované) udělá členy, superadministrátory jejími správci;
- přiřadí jí všechny fronty a auditní záznamy (odebrání superadmina patří platformě);
- nemění hesla, veřejné identifikátory, lístky ani historii.

Superadministrátor se po aktualizaci stává správcem platformy a správcem výchozí organizace, takže
pracuje jako dřív. Nová instalace získá první organizaci při `/first-setup`.

Ověřuje to `tests/Feature/UpgradeMigrationTest.php` (SQLite) a `tests/concurrency/run.php`
(MySQL, MariaDB, PostgreSQL), včetně rollbacku a opakování.

**Rollback kódu** po této migraci vyžaduje opatrnost: starší verze neumí organizace. Zakládání
front v ní selže (chybí `organization_id`), a pokud už existuje druhá organizace, starší kód
izolaci **nezajišťuje**. V takovém případě obnovte zálohu databáze, nebo opravte vpřed.

## Provoz

- **Záloha** je jedna pro celou instalaci. Obnovit data jen jedné organizace ze zálohy nelze bez
  ruční práce.
- **Demo** má jednu chráněnou organizaci, vlastní limit počtu organizací, nelze nahrávat loga a
  reset smí běžet jen nad databází založenou jako demo (musí být bez účtů i organizací).
