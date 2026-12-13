# Backend – stav pre review

Pracovná vetva: `feature/backend-admin-dashboard`. Obsahuje zlúčené FE zmeny kolegov, ich demo SQL skript a nadväzujúce backend napojenia.

## Hotové

- Registrácia/login/logout, heslá, overenie e-mailu, customer/admin oprávnenia a deaktivácia účtu cez `is_active`.
- Pri zmene e-mailu a registrácii na uvoľnenú adresu sa zneplatnia staré resetovacie tokeny. Zmena/reset hesla zneplatní staré prihlásenia; prehliadač meniaci heslo cez profil zostáva prihlásený.
- Správa bicyklov: pridanie, úprava a odstránenie s validáciou a oprávneniami admina. Bicykel s históriou prenájmu nemožno vymazať; možno ho vyradiť. Kategóriu nemožno meniť pri `reserved`, `active` alebo `overdue`; ID a sériové číslo sa pri úprave nemenia.
- Prehľad a detail žiadostí: zákazník vidí iba svoje, admin všetky. API aj prehľady zobrazujú požadovaný termín a typ bicykla už pred schválením; chýbajúce údaje sú „Neuvedené“. Oddelene zostávajú napojené termíny existujúcich prenájmov, bicykle a platobné predpisy vrátane čiastočných úhrad.
- Odoslanie žiadosti: uloží sa vlastník, stav `submitted`, čas podania, požadovaný `start_date`, `end_date` a `bike_type`. Koniec počíta server ako 365 dní od začiatku. OP sa validuje a zapisuje do existujúceho profilu zákazníka a pri neplnoletom jeho zástupcu. Samotné podanie nevytvára prenájom ani rezerváciu.
- Zákazník môže mať najviac jednu čakajúcu žiadosť (`submitted`). Backend blokuje ďalšie podanie aj pri obídení formulára. Vlastnú čakajúcu žiadosť môže zrušiť: uloží sa `cancelled`, čas a zákazník do `reviewed_at/reviewed_by`. Po schválení, zamietnutí alebo zrušení môže podať ďalšiu; už vybavené rozhodnutie nemožno prepísať.
- Podanie vyžaduje voľný bicykel požadovaného typu v stave `ready` na celý termín. Prekrývajúce sa rezervácie/aktívne prenájmy blokujú; nevrátené bicykle po termíne tiež blokujú až do vrátenia. Pri chybe sa žiadosť ani OP neuložia. Táto kontrola bicykel ešte nerezervuje.
- Admin vidí údaje na kontrolu zákazníka/zástupcu a môže novú žiadosť zamietnuť aj schváliť. Schválenie automaticky vyberie vhodný voľný bicykel, uloží admina/čas a vytvorí prenájom `reserved` v jednej transakcii. Kontroluje aj kalendár zákazníka; už posúdenú žiadosť nemožno prepísať.
- Nájomná zmluva (PDF) sa generuje pre konkrétny existujúci prenájom: zákazník, model/evidenčné číslo bicykla, termín a súčty vystavených predpisov nájomného/zábezpeky. Zrušené predpisy sa nezapočítajú, chýbajúce sumy sú označené ako neuvedené.
- Zmluvy sú dostupné z prehľadu žiadostí; zákazník otvorí len vlastné, admin všetky. Dokument používa aktuálne údaje, nejde o archivovanú nemennú snímku.

## Čo ešte treba dohodnúť a dopojiť

- Potvrdiť minimálny vek zákonného zástupcu; zatiaľ sa kontroluje platný dátum mimo budúcnosti. Potvrdiť aj slovenský kalendárny deň pre vek a termíny, keďže aplikácia teraz používa UTC.
- Doplniť odovzdanie a vrátenie bicykla (`reserved → active → closed`) a postup pri pokazenom/stratenom rezervovanom bicykli. Tieto ďalšie procesy sa zatiaľ automaticky nevykonávajú.
- Koordinovať kategórie v tímových dátach: lokálnym fiktívnym bicyklom boli na odsúhlasený test priradené typy (001–004 standard, 005–007 junior, 008–010 senior). Pôvodný demo SQL ich stále nevypĺňa; Classic/Comfort kategóriu neurčujú. Demo žiadosti majú nové termíny/typ tiež prázdne.
- Vznik platobných predpisov ešte čaká na potvrdenie súm a kroku vystavenia. Schválenie vytvorí rezervovaný prenájom; neznamená vystavenie predpisu ani prijatie platby.
- Doplniť PDF predpisu úhrady po potvrdení platobných údajov príjemcu, najmä IBAN.
- Reálne doručovanie e-mailov sa rieši pri hostingu. Lokálne zostáva `MAIL_MAILER=log`; pri kopírovaní HTML overovacieho odkazu treba dekódovať `&amp;` na `&`.
- Pred nasadením koordinovať aktuálnu hosted schému a jej inštalačný postup s DB kolegom; nespúšťať naslepo prekrývajúce sa SQL a Laravel migrácie.

## Overenie a skúšanie

- Kontrola 13. 12. 2026: kompletná sada **567 PHP testov / 2965 assertions** na SQLite `:memory:`, všetkých **40 JS testov**, Pint a build prešli. Konflikty nasledujúcich rozhodnutí, opravy hesiel/e-mailov a rollback sú pokryté; skutočný paralelný súbeh InnoDB nebol osobitne testovaný.
- Používateľ manuálne overil odoslanie žiadosti, schválenie s pridelením bicykla, zamietnutie, zákaznícky prehľad a odmietnutie termínového konfliktu.
- PDF výstup bol vizuálne skontrolovaný na vymyslených testovacích údajoch.
- Schválenie/zamietnutie je na `/admin/dashboard` vo filtri „Nové“; `/admin/rental-applications` je prehľad bez rozhodovacích tlačidiel. Na úspešné schválenie použiť novú žiadosť, účet bez prekrývajúceho sa prenájmu a dostupný typ/termín. Staršie demo žiadosti sú schválené a bez požadovaného termínu/typu; zmluvu možno skúsiť cez „Schválené“ alebo „Všetky“.
- Pôvodné DB skripty neboli upravené. Demo SQL je od DB kolegu; aplikácia ho neimportuje automaticky. Lokálne dáta, konfigurácia, zálohy, certifikáty a logy nepatria do commitu.
