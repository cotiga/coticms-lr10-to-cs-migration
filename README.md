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

Pour les images, **deux options** selon le besoin :

### `migration:normalize-images` — renommage seul (rapide)
Slugifie les base names hérités (`accueils/September2025/LOT 45 AVRIL 25.JPG` → `lot-45-avril-25`) :
**renomme** les dérivés WebP existants + l'original, met à jour la DB. Ne touche pas au filigrane
(les images gardent celui qu'elles ont déjà). Corrige l'aperçu Filament (`[object Object]`). Idempotente.

```bash
pa migration:normalize-images --dry-run
pa migration:normalize-images
```

### `migration:reprocess-images` — régénération (filigrane contrôlé)
**Régénère** les dérivés depuis les fichiers originaux de l'ancien site (slug propre + 6 tailles WebP),
met à jour la DB, supprime les anciens dérivés. **C'est ici que se gère le filigrane** :

- `--watermarked-source` : les images sources ont **déjà** un filigrane → on n'en repose **pas** un 2ᵉ.
- sans l'option : filigrane CS posé normalement (charte graphique).

```bash
pa migration:reprocess-images --dry-run
pa migration:reprocess-images --watermarked-source   # sources déjà filigranées
pa migration:reprocess-images                        # sources sans filigrane → filigrane CS
```

> Renommage **ou** régénération, pas les deux. Régénération si les dérivés actuels sont mauvais
> (double filigrane, mauvaise qualité) ; renommage s'ils sont corrects et qu'il ne manque que le slug.

## Après la migration

```bash
composer remove --dev cotiga/coticms-lr10-to-cs-migration
```

Le filigrane est géré **uniquement** via le paramètre `applyWatermark` déjà présent dans
`ImageService` du socle — **aucune modification du core**. Après migration, les nouveaux uploads
repassent par le socle normalement (filigrane CS selon la charte).
