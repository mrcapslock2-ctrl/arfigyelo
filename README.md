# Árfigyelő

Saját árkövető: vonalkód beolvasása élő kamerával, ár rögzítése boltonként, ártörténet, és a GVH Árfigyelő mai árai a láncokban.

- `www/` – a weboldal (`index.html`) és a szerveroldal (`api.php`, SQLite)
- `deploy/` – Docker + Caddy telepítő (a Teremfoglalóval azonos szerverre)

## Telepítés és frissítés a szerveren (root-ként)

```
git clone https://github.com/mrcapslock2-ctrl/arfigyelo /opt/arfigyelo-src 2>/dev/null || git -C /opt/arfigyelo-src pull
bash /opt/arfigyelo-src/deploy/setup.sh
```

Első megnyitáskor (https://arfigyelo.mpszotar.hu) létre kell hozni az admin fiókot. Az admin a **Felhasználók** gombbal hoz létre további felhasználókat (kezdő jelszóval), adhat/vehet el admin jogot, tilthat le, állíthat új jelszót. Mindenki a közös listába rögzít; minden árnál látszik, ki vitte fel. Felhasználó csak a saját árait törölheti, terméket csak admin.

Az adatok a szerveren a `/opt/arfigyelo/data/arfigyelo.sqlite` fájlban vannak, a frissítés ehhez nem nyúl.
Elfelejtett jelszó: egy másik admin állít újat a Felhasználók panelen. Ha nincs másik admin: `docker exec arfigyelo-web-1 php -r '$d=new PDO("sqlite:/var/arfigyelo/arfigyelo.sqlite");$d->prepare("UPDATE users SET pass=? WHERE name=?")->execute([password_hash("UjJelszo123",PASSWORD_DEFAULT),"admin"]);'`

A GVH-adatok a GVH Árfigyelő oldal belső adatforrásából jönnek (nem hivatalos felület), termékenként legfeljebb óránként egyszer kérdezi le.

## Napi feladat és mentés

A telepítő egy `arfigyelo-daily` időzítőt is beállít (minden nap 05:20 körül): elmenti az összes figyelt termék GVH-árát, és biztonsági mentést készít a `/opt/arfigyelo/data/backups/` mappába (30 napig megőrzi). Kézzel: `systemctl start arfigyelo-daily.service`, napló: `journalctl -u arfigyelo-daily.service`.
Admin a Felhasználók panelen a teljes adatbázist is letöltheti. Visszaállítás: a konténer leállítása után a kiválasztott mentést `/opt/arfigyelo/data/arfigyelo.sqlite` néven kell visszamásolni.

## Offline és közeli boltok

Az app a telefonon tárolódik (service worker), gyenge térerőn is megnyílik; a mentések sorban állnak, és a kapcsolat visszatérésekor felmennek.
A „Közeli boltok” a GVH bolt-listájából és a telefon helyadatából mutatja a legközelebbi boltokat; ha a helyadat engedélyezve van, megnyitáskor magától kiválasztja azt a boltot, amelyikben épp vagy (200 m-en belül).

## Blokk beolvasása

A blokkról a szöveget a szerveren futó Tesseract (magyar nyelvi csomag) olvassa ki – a kép nem megy külső szolgáltatóhoz.
Egy blokksor csak akkor kerül előre kijelölésre, ha ugyanabban a láncban már párosították egy termékkel (betű–szám tévesztésekre érzéketlen, ≥ 88%-os egyezés), és az ár a termék szokásos sávjában van (utolsó saját ár / GVH-árak 60–160%-a). Kedvezményes sor és szokatlan ár: „ellenőrizendő”, nincs előre kijelölve. Mentés csak a felhasználó jóváhagyásával.

## Heti összefoglaló

Az Infláció fül tetején: a kosár heti változása a GVH-árak alapján, akciós termékek, mi drágult / lett olcsóbb. Hétfőnként web push értesítés (tartalom nélküli jelzés, VAPID-aláírással) a feliratkozott eszközökre; iPhone-on csak kezdőképernyőre tett appnál működik.
