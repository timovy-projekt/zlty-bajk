# Backend – stav pre review

Pracovná vetva: `feature/backend-admin-dashboard`. Obsahuje zlúčené FE zmeny kolegov, ich demo SQL skript a nadväzujúce backend napojenia.

## Hotové

- Registrácia/login/logout, heslá, overenie e-mailu, customer/admin oprávnenia a deaktivácia účtu cez `is_active`.
- Prehľad a detail žiadostí: zákazník vidí iba svoje, admin všetky. Napojené sú termíny existujúcich prenájmov, bicykle a platobné predpisy vrátane čiastočných úhrad.
- Čiastočné odoslanie žiadosti: uloží sa vlastník, stav `submitted` a čas podania. OP sa validuje a zapisuje do existujúceho profilu zákazníka a pri neplnoletom jeho zástupcu.
- Admin vidí údaje na kontrolu zákazníka/zástupcu a môže novú žiadosť zamietnuť. Uloží sa admin a čas rozhodnutia; už posúdenú žiadosť nemožno prepísať.
- Nájomná zmluva (PDF) sa generuje pre konkrétny existujúci prenájom: zákazník, model/evidenčné číslo bicykla, termín a súčty vystavených predpisov nájomného/zábezpeky. Zrušené predpisy sa nezapočítajú, chýbajúce sumy sú označené ako neuvedené.
- Zmluvy sú dostupné z prehľadu žiadostí; zákazník otvorí len vlastné, admin všetky. Dokument používa aktuálne údaje, nejde o archivovanú nemennú snímku.

## Čo ešte treba dohodnúť a dopojiť

- **Termín a typ pri novej žiadosti sa zatiaľ iba validujú, neukladajú sa.** Formulár aj potvrdenie na to upozorňujú. Nevzniká rezervácia ani prenájom. Pri skúšobných žiadostiach treba tieto údaje po rozšírení schémy zadať znova.
- DB kolega určí uchovanie požadovaného termínu a typu pred pridelením bicykla. `rental_applications` tieto polia nemá; `rentals` už vyžaduje konkrétny `bike_id`.
- Zosúladiť typy z formulára (`standard`, `junior`, `senior`) s bicyklami v DB. Modely ako Classic/Comfort samy neurčujú tieto kategórie; chýba ich priradenie.
- Dohodnúť, či konkrétny bicykel vyberá admin alebo sa prideľuje automaticky. Potom dokončiť schválenie, dostupnosť v termíne, pravidlá opakovaných žiadostí a vznik platobných predpisov podľa potvrdených súm. **Tlačidlo Schváliť zostáva vypnuté.**
- Doplniť PDF predpisu úhrady po potvrdení platobných údajov príjemcu, najmä IBAN.
- Reálne doručovanie e-mailov sa rieši pri hostingu. Lokálne zostáva `MAIL_MAILER=log`; pri kopírovaní HTML overovacieho odkazu treba dekódovať `&amp;` na `&`.
- Pred nasadením koordinovať aktuálnu hosted schému a jej inštalačný postup s DB kolegom; nespúšťať naslepo prekrývajúce sa SQL a Laravel migrácie.

## Overenie a skúšanie

- Celý predvolený balík: **354 PHP testov / 1892 assertions**, izolovaná SQLite `:memory:`; **31 JS testov**, Pint a `npm run build` prešli.
- PDF výstup bol vizuálne skontrolovaný na vymyslených testovacích údajoch.
- Na zamietnutie vytvoriť zákazníkom novú základnú žiadosť a v admin dashboarde vybrať „Nové“. Existujúce demo žiadosti sú schválené; pri nich skúsiť zmluvu cez „Schválené“ alebo „Všetky“.
- Pôvodné DB skripty neboli upravené. Demo SQL je od DB kolegu; aplikácia ho neimportuje automaticky. Lokálne dáta, konfigurácia, zálohy, certifikáty a logy nie sú súčasťou tejto publikácie.
