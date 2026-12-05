# Árfigyelő

Saját árkövető: vonalkód beolvasása élő kamerával, ár rögzítése boltonként, ártörténet, és a GVH Árfigyelő mai árai a láncokban.

- `www/` – a weboldal (`index.html`) és a szerveroldal (`api.php`, SQLite)
- `deploy/` – Docker + Caddy telepítő (a Teremfoglalóval azonos szerverre)

## Telepítés és frissítés a szerveren (root-ként)

```
git clone https://github.com/mrcapslock2-ctrl/arfigyelo /opt/arfigyelo-src 2>/dev/null || git -C /opt/arfigyelo-src pull
bash /opt/arfigyelo-src/deploy/setup.sh
```

Első megnyitáskor (https://arfigyelo.mpszotar.hu) jelszót kell választani; utána ezzel lehet belépni bármelyik eszközön.

Az adatok a szerveren a `/opt/arfigyelo/data/arfigyelo.sqlite` fájlban vannak, a frissítés ehhez nem nyúl.
Elfelejtett jelszó: `sqlite3 /opt/arfigyelo/data/arfigyelo.sqlite "DELETE FROM settings WHERE k='pass'; DELETE FROM tokens;"` – utána újra lehet jelszót választani.

A GVH-adatok a GVH Árfigyelő oldal belső adatforrásából jönnek (nem hivatalos felület), termékenként legfeljebb óránként egyszer kérdezi le.
