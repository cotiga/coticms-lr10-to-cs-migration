# cotiga/coticms-lr10-to-cs-migration

Outillage **autonome** de reprise d'un ancien site (LR10 / ancien CotiCMS) vers **CS**.
À installer le temps de la migration, puis **à retirer** — le core et le starter ne contiennent aucun code de reprise.

## Installation (sur le projet à migrer)

```bash
composer require --dev cotiga/coticms-lr10-to-cs-migration:dev-main
```

## Commandes

### `migration:import-views {legacy_db}`
Importe les compteurs de visites legacy (`view_cnt` des tables `accueils` / `pages` / `annonces`)
vers `view_logs`, sous forme de lignes pondérées (`quantite = N`, mapping par `id`).
Prérequis : la base legacy est sur le même serveur MySQL, accessible en `SELECT`.
Idempotente (supprime les lignes legacy `quantite > 1` puis réinsère).

```bash
pa migration:import-views kala_db
```

### `migration:normalize-images`
Slugifie les base names d'images hérités (`accueils/September2025/LOT 45 AVRIL 25.JPG` → `lot-45-avril-25`) :
renomme les dérivés WebP (`{folder}/{size}/...`) + l'original, et met à jour la DB.
Corrige l'aperçu Filament FileUpload (`[object Object]` + spinner). Idempotente, saute ce qui est déjà propre.

```bash
pa migration:normalize-images --dry-run   # prévisualiser
pa migration:normalize-images             # appliquer
```

## Après la migration

```bash
composer remove --dev cotiga/coticms-lr10-to-cs-migration
```

## Filigrane
Le traitement d'images du socle accepte déjà `ImageService::process(..., applyWatermark: false)`.
Si les images sources portent déjà un filigrane, la (re)génération côté migration passe ce paramètre
à `false` — aucune modification du core. Après migration, le filigrane CS reprend normalement.
