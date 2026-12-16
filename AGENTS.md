# Mým agentům!

Je mým vroucím přáním, aby tento soubor provázel každého AI agenta pracujícího s kódem v tomto repozitáři.

Popisuje MCP server pro účetní software Pohoda (mServer XML API).

## Architektura

- `server.php` -- vstupní bod; skládá MCP server (`mcp/sdk`), registruje `McpTools` se sdíleným `PohodaClient` v kontejneru SDK a obaluje jeho reference handler do `McpToolCallGuard`. Attribute discovery běží nad `src/`. Pokud jsou nastaveny env `POHODA_EXE_PATH` a `POHODA_CONFIG_NAME`, předá se `PohodaClient`u `MServerController` pro lazy autostart mServeru.
- `src/McpTools.php` -- tenký MCP adaptér s `#[McpTool]` atributy, mapuje MCP parametry na PohodaClient metody
- `src/McpToolCallGuard.php` -- dekoruje reference handler SDK: `ToolCallException` propouští beze změny, `InvalidArgumentException` předá jako čistou zprávu, jakýkoli jiný `Throwable` obalí jeho třídou a file:line
- `src/PohodaClient.php` -- HTTP klient pro mServer, doménové metody (createInvoice, createStock, ...), XML stavba přes XmlBuilder. Volitelně drží `MServerController` (přes `setController()`); když se request k mServeru nepřipojí, spustí ho přes controller a request zopakuje. Při destrukci ho zase zastaví, ale jen pokud ho sám startoval.
- `src/XmlBuilder.php` -- staví Pohoda XML požadavky pomocí XMLWriter, data jako vnořené PHP pole
- `src/Response.php` -- parsovaná odpověď z mServeru s `isOk()`, `toArray()`, seznam `ResponseItem`
- `src/ResponseItem.php` -- jeden záznam z odpovědi s `id`, `state`, `note`, `data`, `isOk()`
- `src/MServerController.php` -- spouští/zastavuje Pohoda mServer přes `pohoda.exe /HTTP`, non-blocking launch + polling `PohodaClient::getStatus()`

## Pohoda mServer API

- Komunikace přes HTTP POST na `/xml` endpoint
- Autentizace hlavičkou `STW-Authorization: Basic {base64(user:pass)}`
- Požadavky zabaleny v `<dat:dataPack>` obálce s ICO firmy
- Odpovědi v `<rsp:responsePack>` s atributem `state="ok"|"error"`
- Selhání se hlásí na třech úrovních a vyšší úrovně přitom zůstávají `ok`: `responsePack` (vadná obálka, špatné IČO, důvod v `note`), `responsePackItem` (porušené schéma, neznámý element, důvod v `note`), vnořená odpověď jako `adb:addressbookResponse` (neúspěšný import, `rdc:id` 0, důvod v `rdc:importDetails`). `Response::isOk()` kontroluje všechny tři. Varování má být podle schématu jen v `rdc:detail`, na mServeru ověřené není, proto vnořenou odpověď kód bere za selhání jen při `error`.
- Bajty 0x81, 0x83, 0x88, 0x90 a 0x98 nejsou ve Windows-1250 definované: mServer je do odpovědi zapíše a libxml ji pak nepřečte. Stačí jeden takový záznam v databázi a padá výpis celé agendy.
- XML namespace schémata: `http://www.stormware.cz/schema/version_2/*.xsd`
- Kódování: `build()` deklaruje Windows-1250 a převod dělá XMLWriter, `buildRaw()` posílá řetězec beze změny a deklaruje UTF-8. mServer přijímá obojí; azbuka a emoji se neuloží, zpět se přečtou jako `?`.
- Databáze drží bajty Windows-1250, ale mServer je převádí na Unicode a zpět podle ANSI kódové stránky Windows. Při stránce 1252 proto zápis ztrácí háčky (`ř` se uloží jako `r`) a čtení vrací `ř` jako `ø`, v odpovědi číselnou entitou `&#248;`. `PohodaClient` to obchází v `sendXml()`: požadavek nese bajty Windows-1250 ohlášené jako Windows-1252, takže projdou do databáze beze změny, a v odpovědi se entity vracejí na bajty Windows-1250. Dělá to jen tehdy, když mServer běží na tomtéž počítači (podle hostitele v URL) a jeho ANSI stránka je 1252. Ověřeno 16. 12. 2026 na verzi 11808.4 zápisem, čtením i filtrem podle firmy, proti obsahu databáze přes ODBC.
- Texty, které skládá sama Pohoda (hlášky v `note`, názvy jako `Príkazem`), o háčky při stránce 1252 přicházejí dál.
- Atribut `note` v `dat:dataPack` je podle schématu povinný, i když je prázdný

## Schéma a agendy

- Agenda `invoice` vyžaduje atribut `invoiceType`, jinak mServer vrátí error
- Typ faktury (`inv:invoiceTypeType`, stejný pro atribut výpisu i pro `inv:invoiceType` v hlavičce dokladu) má podle `invoice.xsd` víc hodnot: dobropis `issuedCreditNotice` a `receivedCreditNotice`, vrubopis, zálohová, proforma a další. Nástroje pouštějí faktury a dobropisy (`PohodaClient::InvoiceTypes`).
- Vystavení dobropisu (`issuedCreditNotice`) mServer verze 11808.4 nad jednotkou daňové evidence odmítl chybou 114 „Záznam nelze uložit. Nesprávný typ dokladu.“ (15. 12. 2026, záporné ceny, bez DPH); jestli projde jinde, ověřené není. Výpis s `invoiceType` `issuedInvoice` dobropis nevrací; výpis s `issuedCreditNotice` ověřený není. Položky dobropisu mají zápornou cenu.
- Tatáž jednotka má účetní období do 31. 12. 2010: u dokladu s pozdějším datem vrací mServer varování 606 „Datum není z účetního období“. Je to jen varování, samo vystavení nezastaví.
- `partnerDic` u `create_invoice` proti mServeru ověřený není.
- Vazbu dobropisu na původní fakturu schéma pro českou verzi nemá: `inv:originalDocumentNumber` je jen pro SK, `inv:originalDocument` slouží jako variabilní symbol při likvidaci
- Agenda `addressbook` má `versionAttr` = `addressBookVersion` (camelCase), ostatní agendy mají `{agenda}Version`
- Filtry pro doklady: id, dateFrom, dateTill, selectedCompanys, selectedIco, selectedNumbers, lastChanges
- Pozor na namespace ve filtru `selectedNumbers`: obaly `ftr:number` a `ftr:selectedNumbers` jsou v `ftr:`, ale vnořený `typ:numberRequested` je v `typ:` (schéma sdílí strukturu s datovým typem `typ:number`, který pojmenovává hodnotu `numberRequested`). Záměna za `ftr:numberRequested` způsobí schema validation error.
- Filtry pro zásoby: id, code, name, EAN, PLU, storage, store, internet, lastChanges
- Filtry pro adresář: id, company, ico, lastChanges; `ftr:company` a `ftr:ico` jsou přímo ve filtru, obaly `selectedCompanys` a `selectedIco` z dokladů schéma adresáře nezná
- `contract` používá vlastní namespace `lCon` a `list_contract.xsd`, ostatní dokladové agendy sdílejí `lst` a `list.xsd`
- `centre` používá `lCen`/`list_centre.xsd`, `activity` používá `lAcv`/`list_activity.xsd`
- Starší verze Pohody odmítá `lst:listAccountancyRequest`, `lCen:listCentreRequest` a `lAcv:listActivityRequest` hláškou `Neznámá žádost`; novější verze neověřené
- Tisk přes `<prn:print>` požaduje agendu česky (`vydane_faktury`, `zasoby`, ...) a ID tiskové sestavy; podporuje čtyři výstupy: na tiskárnu, PDF soubor, PDF jako Base64 v odpovědi, odeslání emailem
- Editace faktur přes XML API není podporována; zásoby a objednávky mají `actionType` pro update

## HTTP a lokální IO

- Status endpoint `/status` vrací plain text, ne XML — `PohodaClient::getStatus()` to ošetřuje tak, že při neparsovatelné odpovědi vrátí `['message' => $text]`
- mServer zpracovává požadavky sekvenčně a souběžné requesty serializuje (empiricky, Stormware to explicitně nedokumentuje)
- mServer naslouchá jen na IPv4; PHP `file_get_contents`/`fsockopen` s hostem `localhost` jde nejdřív na IPv6 (`::1`) a čeká na timeout — používat `127.0.0.1`. Curl si IPv4 fallback zařídí sám, proto `PohodaClient` přes curl funguje i s `localhost`.
- mServer občas vrátil HTTP 500 s prázdným tělem; příčina není známá a při opakování volání se neprojevil

## Správa procesu (CLI a MServerController)

- mServer lze ovládat z CLI: `pohoda.exe /HTTP start|stop|restart "<konfigurace>"`. `stop /f` vynutí ukončení.
- `pohoda.exe /HTTP list` a `list:xml` empiricky nevracejí nic do stdoutu (aspoň u Pohody 2018) — nelze se na ně spoléhat pro programové zjištění stavu; místo toho polluj `PohodaClient::getStatus()`.
- `pohoda.exe /HTTP start "<conf>"` z PHP blokuje `exec()` dokud mServer neskončí (pravděpodobně kvůli nezavřenému stdout handle, ale nepotvrzeno). Workaround v `MServerController`: spouštění přes Windows `start "" /B` (`pclose(popen(..., 'r'))`), aby se proces odpojil.
- **Autostart v `PohodaClient::httpRequest()`** běží při každém requestu, který se nepřipojí (`CURLE_COULDNT_CONNECT`), takže mServer spustí znovu i poté, co ho mezitím zastavilo jiné sezení nebo skript. Zopakuje se jen request, který mServer nedostal; po timeoutu se už neposílá znovu, protože ho mServer mohl zpracovat. Příznak `$starting` brání rekurzi: controller v polling smyčce volá `$client->getStatus()`, jehož nepřipojený request pak spouštění nezačne znovu.
- `__destruct` zastaví mServer pouze pokud `$controllerStarted = true`, tj. pokud autostart skutečně proběhl. Pokud mServer už běžel při prvním tool callu, neukončujeme ho.

## Konvence XML builderu

- Data se předávají jako vnořené PHP pole, klíče jsou prefixované namespace (např. `'inv:date' => '2024-01-15'`)
- `null` a `''` hodnoty se přeskakují, `[]` zapíše prázdný element
- Booleans se píší jako `'true'`/`'false'`
- `@`-prefixované klíče v poli jsou XML atributy (např. `'@agenda' => 'vydane_faktury'`)
- Numerické klíče slouží pro opakované elementy (pole polí)

## Testy

- Unit testy v `tests/*.phpt` přes Nette Tester (`tests/McpTools.phpt`, `tests/PohodaClient.phpt`, `tests/Response.phpt`, `tests/XmlBuilder.phpt`). Spouští se `vendor/bin/tester tests`.
- `tests/MServerAutostart.phpt` místo mServeru spouští vestavěný server PHP (`tests/fixtures/mserver.php`); falešný controller dědí finální `MServerController` díky `dg/bypass-finals`.
- `tests/bootstrap.php` inicializuje Tester; `tests/output/` je generovaný (neversionovaný).
- Smoke test MCP serveru přes stdio transport (neprovádí skutečné HTTP volání na mServer, jen inicializuje protocol):

```bash
echo '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-03-26","capabilities":{},"clientInfo":{"name":"test","version":"1.0"}}}' | \
  POHODA_URL=http://127.0.0.1:444 POHODA_ICO=12345678 POHODA_USERNAME=Admin POHODA_PASSWORD= \
  php server.php
```
