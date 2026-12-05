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
