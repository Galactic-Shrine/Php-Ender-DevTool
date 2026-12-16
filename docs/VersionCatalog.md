# Versions affichées dans la DevBar

En environnement `dev`, une application qui active DevTool et sa barre peut afficher les versions installées sur les réponses HTML locales. Les restrictions d’accès de DevTool restent applicables. Les requêtes distantes, les réponses JSON et les environnements `test` et `prod` ne reçoivent pas la barre.

## Sources des badges

| Badge | Valeur affichée | Clé dans le catalogue |
| --- | --- | --- |
| Ender | Version Composer de `ender/framework` | `ender/framework` |
| Ender Application | Version Composer de `ender/application`, si la version du métapaquet est absente | `ender/application` |
| Odyssey TE | Version Composer de `galactic-shrine/odyssey`, si elle est renseignée | `galactic-shrine/odyssey` |

La zone **Environnement** du profileur affiche aussi les versions installées d’Ender et d’Odyssey TE, lorsqu’elles sont connues. PHP y apparaît une seule fois. La fiche de détail reprend la version enregistrée lors de la requête. L’historique indique `PHP_VERSION` pour le processus en cours. La barre compacte ne reçoit ni la version ni les correctifs de PHP, même si le catalogue partagé contient une entrée `php`.

La barre utilise `Composer\InstalledVersions::getPrettyVersion()`. Les versions déclarées par les dépôts Composer de type `path` peuvent différer des tags publiés. Le badge décrit le paquet tel que Composer le connaît. Une version absente ne produit aucun badge pour ce paquet. Odyssey reste la dépendance de rendu de DevTool.

La flèche indique le plus grand correctif stable strictement supérieur de la même série majeure.mineure pour le même paquet. Seuls trois nombres décimaux sans zéro initial superflu, éventuellement précédés de `v`, sont comparés. Une alpha, une RC, une branche de développement ou une version non reconnue reste affichée sans flèche. L’absence de flèche ne garantit ni la fraîcheur de l’installation ni son support.

## Choisir une source locale

Le module charge la source une fois à son enregistrement. L’affichage réutilise les données obtenues. Il n’exécute aucune commande Composer ou Git et ne consulte aucun serveur.

L’ordre de priorité est le suivant.

1. Le paramètre existant `devtool.version_catalog` accepte toujours une table de listes de versions par paquet. Dans une configuration par fichiers, il accepte aussi un chemin JSON, par exemple `%project_dir%/var/devtool/versions.json`. Une table vide ou un chemin vide désactive la comparaison.
2. En l’absence du paramètre, la variable d’environnement `ENDER_DEVTOOL_VERSION_CATALOG` permet d’indiquer un chemin. Cette solution fonctionne également avec la configuration SQL structurée sans modifier `package_devtool`.
3. Sans l’un ni l’autre, le module cherche `var/devtool/versions.json` sous la racine du projet.

Utiliser un fichier privé au projet, hors de la racine publique. Un chemin relatif part de la racine du projet. Un chemin absolu doit commencer par cette même racine. Les URL, les partages réseau, les segments de remontée et les liens symboliques sont refusés. Un fichier absent, illisible, trop grand ou invalide laisse les badges installés visibles sans comparaison. Le module ne tente aucune source distante de remplacement.

## Contrat JSON proposé pour le site et la CLI

Le [schéma JSON v1](VersionCatalog.schema.json) décrit un instantané de comparaison. Il peut être produit hors requête par un éditeur de confiance. La DevBar ne le crée pas et ne le met pas à jour.

- Limite de lecture de 1 Mio, texte JSON en UTF-8.
- Le champ `schema` vaut l’entier `1`. Le champ `packages` est un objet non vide indexé par `php` ou un nom de paquet Composer en minuscules.
- Chaque liste contient des versions distinctes. Les préversions avec suffixe sont acceptées dans le document et exclues de la comparaison. L’ordre des valeurs est libre.
- Une entrée invalide invalide l’instantané entier. La table historique intégrée aux paramètres garde son fonctionnement antérieur.

Les [données de test](../tests/Fixtures/Versions.json) sont fictives. Elles ne constituent ni un inventaire officiel ni une source à installer. Le [contre-exemple](../tests/Fixtures/InvalidVersions.json) doit être refusé par le schéma et par le chargeur.

Pour vérifier les deux fichiers avec PowerShell 7 depuis ce dépôt, la première commande doit retourner `True`, la seconde doit signaler une valeur non textuelle.

```powershell
Test-Json -LiteralPath tests/Fixtures/Versions.json -SchemaFile docs/VersionCatalog.schema.json
Test-Json -LiteralPath tests/Fixtures/InvalidVersions.json -SchemaFile docs/VersionCatalog.schema.json
```

## Étapes restant à décider

Avant toute diffusion, désigner la source officielle et les responsables de la génération, de la vérification et de la distribution des instantanés. Prévoir un remplacement atomique du fichier local et le renouvellement des processus persistants. Le site et la CLI doivent encore adopter et tester ce contrat. Les éventuelles métadonnées de support par série, dates et désignations LTS relèvent des décisions de publication. La DevBar ne les déduit pas.
