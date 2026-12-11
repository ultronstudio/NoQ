# Doménový model front

Tento dokument popisuje doménovou a databázovou vrstvu NoQ: entity, jejich
vztahy, stavové automaty a hlavní invarianty. Nasazení popisuje
[deployment.md](deployment.md).

## Entity

Organizace, členství a izolaci popisuje [multi-tenancy.md](multi-tenancy.md).

### User

Operátor/správce. Existoval už před tímto milníkem (Fortify). Vlastní
`VirtualQueue` záznamy a může otevírat/zavírat `QueueSession`.

### VirtualQueue

Dlouhodobá definice fronty, např. „Studijní oddělení“. Nese název, popis
a vlastníka (`user_id`). Veřejný identifikátor je `public_id` (ULID),
budoucí veřejná URL fronty i QR kód z něj budou vycházet — nikoliv z
interního `id`.

### QueueSession vs. VirtualQueue

`VirtualQueue` je definice, `QueueSession` je jedno konkrétní provozní
spuštění této definice. Pro „Studijní oddělení“ vznikne nová `QueueSession`
každý den, kdy se fronta znovu otevře. Díky tomu:

- historie front jednotlivých dnů/směn zůstává oddělená (každá session má
  svoje vlastní číslování od 1),
- uzavření dne nemaže ani neresetuje definici fronty,
- statistiky lze později počítat po jednotlivých sezeních i souhrnně.

### ServicePoint

Obslužné místo uvnitř `VirtualQueue` (např. „Přepážka 1“). Neaktivní
service pointy se nemažou (`is_active = false`), aby zůstala zachovaná
historie, ke kterému přepážce byl návštěvník obsloužen.

### QueueEntry

Anonymní pořadový lístek návštěvníka v rámci jedné `QueueSession`. Návštěvník
nikdy není `User` — nemá jméno, e-mail, telefon ani uloženou IP adresu.
Jediná vazba na návštěvníka je hash jeho tracking tokenu.

### QueueEntryStatusChange

Neměnný historický záznam jedné změny stavu `QueueEntry`. Nemá `updated_at`
(`QueueEntryStatusChange::UPDATED_AT === null`) — řádek se po vytvoření nikdy
needituje.

## Vztahy

```
Organization 1---N VirtualQueue
Organization N---N User (organization_user, s rolí)
User 1---N VirtualQueue
VirtualQueue 1---N QueueSession
VirtualQueue 1---N ServicePoint
QueueSession 1---N QueueEntry
ServicePoint 1---N QueueEntry (nullable, obsluhující přepážka)
QueueEntry 1---N QueueEntryStatusChange
ServicePoint 1---N QueueEntryStatusChange (nullable)
User 1---N QueueSession (opened_by_user_id, closed_by_user_id)
User 1---N QueueEntryStatusChange (changed_by_user_id, nullable)
```

Eloquent metody jsou v `App\Models\*` (`user()`, `sessions()`,
`servicePoints()`, `activeSession()`, `entries()`, `statusChanges()`, …) —
viz docblocky jednotlivých modelů pro přesné generické typy.

## Stavové enumy

- `QueueSessionStatus`: `Open`, `Paused`, `Closed`.
- `QueueEntryStatus`: `Waiting`, `Called`, `Serving`, `Completed`, `Cancelled`, `NoShow`.
- `StatusChangeActor`: `Visitor`, `Operator`, `System`.
- `ServiceStrategy`: `Fifo` (výchozí), `Manual`.
- `QueueOperationMode`: `Recurring`, `OneTime`.
- `NumberResetRule`: `PerSession`, `Daily`, `Never`.

## Stavový automat QueueSession

```
(vytvoření) -> Open
Open -> Paused   (PauseQueueSession)
Paused -> Open   (ResumeQueueSession)
Open|Paused -> Closed (CloseQueueSession)
```

`Closed` je terminální. Uzavřít nelze, dokud je někdo přivolán nebo obsluhován;
čekající lístky se při uzavření zruší se záznamem v historii.

## Stavový automat QueueEntry

```
NULL     -> Waiting     (JoinQueue)
Waiting  -> Called      (CallNextEntry)        přivolán, očekává se dostavení
Waiting  -> Cancelled   (CancelEntry, CloseQueueSession)
Called   -> Serving     (StartServingEntry)    dostavil se
Called   -> NoShow      (MarkEntryNoShow po 4 min, ExpireCalledEntries po 5 min)
Called   -> Cancelled   (CancelEntry)
Serving  -> Completed   (CompleteEntry)
Serving  -> Cancelled   (CancelEntry, jen obsluha)
```

Všechny změny jdou přes `TransitionsQueueEntryStatus::transition()`, která zamkne
běh i lístek, ověří přechod, uloží stav a zapíše `QueueEntryStatusChange`
(včetně důvodu zrušení). Lístek uzavřeného běhu měnit nelze.

Čas přivolání se neukládá zvlášť: je to `created_at` záznamu o přechodu do
`Called`. Odpočet v prohlížeči se z něj jen zobrazuje.

## Obslužná místa a pracovníci

Přivolat lze jen k místu, které je aktivní, nearchivované, volné (nikdo `Called`
ani `Serving`) a má pracovníka s aktivním účtem. Jeden člověk smí být pracovníkem
nejvýše jednoho místa napříč frontami téže organizace (`AssignRole`, zámek na uživateli).
Archivace místa pracovníky uvolní.

## Strategie odbavování

`App\Queue\Dispatch\DispatchStrategy` rozhoduje, který lístek se volá a jakou
pozici vidí návštěvník. `FifoStrategy` volá nejnižší číslo, `ManualStrategy`
volá lístek vybraný obsluhou a pozici nezobrazuje. Další pravidlo = nový case
v `ServiceStrategy` a nová implementace.

## Časová dostupnost

`App\Support\Queue\QueueSchedule` vyhodnocuje dostupnost v časovém pásmu fronty
(polouzavřené intervaly). `JoinQueue` ji vynucuje na serveru. `SyncQueueSchedule`
automaticky otevírá a zavírá běhy; běží z plánovače i při návštěvě stránek.
Běh uzavřený ručně se v tomtéž okně znovu neotevře.

## Bezpečnost tracking tokenu

Token má 256 bitů z `random_bytes`; v databázi je jen jeho SHA-256. Návštěvníkovi
se předá v šifrované `HttpOnly` cookie (`noq_ticket_<fronta>`) ještě před vstupem
a server ho čte při každém požadavku, takže není ve stavu Livewire ani v HTML.
Opakovaný vstup se stejným tokenem vrátí tentýž lístek; po ukončeném lístku se
přejde na token odvozený pomocí HMAC, takže ani souběžné požadavky nevytvoří dva.
Po smazání cookies návštěvníka rozpoznat nelze; zneužití omezuje rate limit.

## Concurrency

Pořadí zámků je vždy fronta → běh → lístek.

- `JoinQueue`: zámek běhu chrání číslování, kapacitu i idempotenci.
- `CallNextEntry`: výběr místa i lístku pod jedním zámkem běhu.
- `OpenQueueSession`: zámek fronty, nejvýše jeden aktivní běh.
- `UserAdministration`: zámek superadministrátorů, aby vždy zůstal aktivní.

SQLite nemá řádkové zámky, proto používá transakce `IMMEDIATE`. MySQL/MariaDB
běží s `READ COMMITTED`. Skutečný souběh ověřuje `tests/concurrency/run.php`
(paralelní procesy), v CI nad MySQL, MariaDB a PostgreSQL. PHPUnit nad SQLite
souběh neověřuje.

## Proč se nepočítá a neukládá `current_position`

Pozice čekajícího lístku se dá vždy odvodit z existujících dat: počet
`QueueEntry` ve stavu `Waiting` ve stejné `QueueSession` s nižším `number`,
plus 1 (`QueueEntry::position()`). Uložený sloupec by se musel
přepočítávat při každé změně stavu kterékoli entry před ním ve frontě —
další zdroj nekonzistence navíc k údaji, který je stejně levný spočítat
za běhu. Index `(queue_session_id, status, number)` dělá tento dotaz rychlým.

## Proč QR kód není v databázi

QR kód je čistě vizuální derivace veřejné URL fronty, která vychází z
`VirtualQueue::public_id`. Jeho uložení by znamenalo redundanci (stejná
informace existuje dvakrát) a riziko, že se QR a URL rozejdou po změně
domény nebo formátu. QR se bude generovat on-the-fly z `public_id` v
pozdějším milníku.

## Účty: pozvánky a hesla

```
(pozvání) -> čeká na aktivaci --(odkaz)--> aktivní
aktivní --(vynucený reset)--> čeká na nové heslo --(odkaz)--> aktivní
```

Vše obstarává `App\Actions\Users\AccountLinks` nad password brokery Laravelu
(`users` pro obnovu, `invitations` pro pozvánky). Bezpečnostní invarianty:

- v databázi je jen hash tokenu; nový odkaz zneplatní všechny starší;
- vydání, zneplatnění i použití zamyká řádek uživatele, takže token projde jen jednou
  (ověřuje `tests/concurrency/run.php`);
- čekající, deaktivovaný ani resetovaný účet se nepřihlásí; obnova hesla neaktivuje účet
  a nezruší deaktivaci;
- změna e-mailu a deaktivace odkazy ruší; po nastavení hesla končí všechny relace;
- token se z adresy hned přesune do serverové relace a není v logu aplikace, auditu
  ani ve stavu Livewire;
- „Zapomněli jste heslo?“ odpovídá vždy stejně a e-mail posílá až po odpovědi;
- `email_verified_at` se nastaví jen tehdy, když odkaz putoval výhradně e-mailem.
  Odkaz zobrazený správci poštovní schránku neověřuje.

Veřejná registrace je vypnutá. `must_change_password` zůstává pro dočasná hesla z příkazové
řádky a ze starší verze aplikace.

## Role

Správce platformy (`users.is_super_admin`), správce a člen organizace (`organization_user`),
vlastník fronty (`virtual_queues.user_id`), vedoucí a pracovník místa (`role_assignments`),
anonymní návštěvník. Vše pod úrovní platformy platí jen uvnitř jedné organizace; tabulka
oprávnění je v [multi-tenancy.md](multi-tenancy.md). Účty s historií se nemažou, jen deaktivují.
Důvody destruktivních akcí jsou v `audit_logs`.

## Normalizace (3NF)

Schéma je navržené v podstatě ve 3NF: každá tabulka má jediný účel,
neobsahuje odvozené/počítané sloupce (pozice, statistiky) a cizí klíče
odkazují jen na primární klíče. Výjimkou je `queue_entries.status`
a `queue_sessions.status`, které jsou denormalizovaný „aktuální stav“ nad
historií v `queue_entry_status_changes` — to je úmyslné: dotazy na aktuální
stav (např. „kdo čeká“) jsou časté a historická tabulka by pro ně vyžadovala
dražší korelovaný poddotaz. Historie samotná žádný podobný duplicitní údaj
neobsahuje.

## Hlavní invarianty a jejich vynucení

| # | Invariant | Kde je vynucen |
|---|---|---|
| 1 | `public_id` fronty je unikátní | DB `UNIQUE` |
| 2 | Nejvýš jeden aktivní běh fronty | `OpenQueueSession` + zámek |
| 3 | Číslo lístku je unikátní v běhu | DB `UNIQUE`, zámek v `JoinQueue` |
| 4 | Kapacita se nepřekročí | `JoinQueue` pod zámkem |
| 5 | Jeden aktivní lístek na token | `JoinQueue` + DB `UNIQUE` na hash |
| 6 | Jeden návštěvník na obslužném místě | `CallNextEntry` pod zámkem |
| 7 | Přivolání jen k místu s pracovníkem | `ServicePoint::available()` |
| 8 | Jeden člověk nejvýše na jednom místě | `AssignRole` pod zámkem |
| 9 | Uzavřený běh ani jeho lístky se nemění | `transition()`, akce nad během |
| 10 | Každá změna stavu má záznam | `transition()` |
| 11 | Vždy existuje aktivní superadministrátor | `UserAdministration` |
| 13 | Data organizace vidí jen její členové a vstoupivší správce platformy | `Tenancy`, policies |
| 14 | Fronta patří právě jedné organizaci a nepřesouvá se | DB `NOT NULL` + FK, model |
| 15 | Zastavená organizace neotevírá, nevolá ani nepřijímá | akce nad frontou |
| 16 | Správce organizace nezíská moc nad účtem z jiné firmy | `Memberships` pod zámkem |
| 17 | Organizace má stále funkčního správce (měnit smí jen platforma, když ho nemá) | `Memberships` |
| 12 | Historie se nemaže | `DeleteQueue`, `ServicePointManager`, `UserAdministration` |

## Databázová přenositelnost

Migrace používají jen Laravel Schema Builder (`foreignId`, `char`, `string`,
`unsignedInteger`, `unsignedSmallInteger`, `boolean`, `timestamp`) a explicitní
`$table->unique()`/`$table->index()`/`$table->foreign()` volání — žádné
PostgreSQL-specifické partial unique indexy ani MySQL-specifické konstrukce.
Invariant „nejvýš jedna aktivní session“ je proto vynucen v aplikační vrstvě
(zámek + transakce), ne databázovým constraintem, aby fungoval stejně na
SQLite, MySQL i PostgreSQL. `sqlite.foreign_key_constraints` je v projektu
zapnuté (`config/database.php`), takže `ON DELETE CASCADE/RESTRICT/SET NULL`
platí i v testech nad SQLite.
