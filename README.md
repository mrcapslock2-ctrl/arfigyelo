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
