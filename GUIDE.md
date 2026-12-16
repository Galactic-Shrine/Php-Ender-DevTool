# Ender DevTool

Profiler HTTP et barre de débogage, activés uniquement en développement local. Ce projet est autonome ; Doctrine est optionnel dans Php-Ender-DevToolDoctrine.

L'historique utilise le stockage sélectionné par l'application : MySQL, SQLite, JSON ou YAML. Paramètres et activation restent dans la configuration persistée. Les dépendances sont installées dans le squelette et les démonstrations HTTP ; la recette ender/devtool permet de les activer.

Guide complet et adresses locales (`Php-Ender-Documentation/DEVTOOL.md`) · Recettes (`Php-Ender-Documentation/RECIPES.md`)

Tests depuis Php-Ender-QualityAssurance :

    php vendor/bin/phpunit --configuration phpunit.xml --filter DevToolTest

L’interface complète, y compris la barre, est rendue par **OdysseyTE** à partir du dossier templates. Les [indicateurs de version](docs/VersionCatalog.md) utilisent un instantané local. Le contrôleur prépare uniquement les données des vues ; les tests vérifient le rendu Odyssey et l’échappement automatique.

La barre propose « Replier » puis « Ouvrir DevTool », à la souris ou au clavier (Entrée/Espace). Elle réserve un espace dans la page pour rendre le pied de page accessible jusqu'en bas. Le contrôle utilise les éléments HTML natifs `details`/`summary`, sans JavaScript, et s'ouvre par défaut à chaque navigation. Sur une fenêtre étroite, les liens de la barre défilent horizontalement.

Les erreurs HTTP 5xx de développement local utilisent `templates/error.odyssey`. Le bandeau, l’origine de l’exception et les douze premiers appels restent lisibles sur écran étroit. Le style embarqué est autorisé par un nonce CSP, ce qui permet aussi d’afficher les erreurs interceptées avant le démarrage du noyau. La barre apparaît lorsque le profil DevTool a pu être enregistré. Le noyau fournit la locale active à la page (français ou anglais) et le statut HTTP ainsi que l’en-tête `Retry-After` sont conservés.

La page affiche seulement un libellé HTTP public, les noms techniques, les noms de fichier et les lignes. Les messages bruts, arguments et chemins absolus ne sont pas inclus. Si Odyssey est indisponible, la réponse locale retombe sur une seule ligne de texte avec le statut et son libellé.

### Configuration SQL par tables

Depuis la correction du 12 décembre 2026, MySQL et SQLite utilisent exclusivement les tables relationnelles `devtool_*`, quel que soit le layout de configuration. Le runtime DevTool ne lit ni n'écrit `ender_documents`. JSON et YAML conservent leurs adaptateurs de fichiers.

`devtool_profile` contient les colonnes typées de chaque requête; `devtool_request_query_key`, `devtool_route_parameter`, `devtool_exception`, `devtool_exception_frame` et `devtool_span` conservent les collections et relations. `devtool_stream` porte la révision de l'historique, indépendante de la configuration; `devtool_schema` contrôle la propriété du schéma. Aucune colonne `payload`, JSON de profil complet, ni objet sérialisé n'est stocké dans ces tables.

Avec le module activé en développement, `php bin/console devtool:storage` affiche un plan sans écriture; ajouter `--execute` pour provisionner explicitement. Aucune table n'est créée pendant une requête HTTP. La connexion doit avoir un backend SQL et le composant `ender/doctrine-dbal` installé, comme pour le stockage SQL de configuration.

Pour reprendre un historique, exporter dans un nouveau fichier privé la forme `{ "key": "devtool.…", "revision": 36, "data": { "profiles": [] } }`, en conservant tous les profils et les fractions des nombres flottants. Planifier avec `devtool:storage --file=export.json`, puis ajouter `--execute` après sauvegarde. Toute collision, champ inconnu ou cible occupée bloque l'import. Les jetons, dates, types, ordre et révision sont comparés après insertion transactionnelle. Le fichier et la table source restent intacts. Le DDL MySQL n'est pas transactionnel : après une interruption, inspecter les tables déjà créées avant toute reprise.

`devtool:storage --export=nouveau-fichier.json` exporte la totalité de l'historique SQL avec sa révision, sans modifier la base; le fichier doit être absent et son dossier privé. Un retour à l'ancien adaptateur nécessite une restauration explicite de cet export dans une cible vide, puis de l'ancien paquet. Cette conversion inverse est testée sur des bases jetables; aucune restauration ni suppression de table réelle n'est automatique. L'ancienne table peut rester visible mais inutilisée, jusqu'à une décision d'archivage réversible après inventaire de ses autres consommateurs.

L'import ne purge aucun profil, même expiré. Ensuite, les limites existantes de durée, nombre et taille de l'historique restent applicables aux écritures normales. Les suppressions de profils devenus hors rétention ne concernent que les nouvelles tables, avec cascade des lignes liées. Les profils déjà présents sont immuables; les écritures concurrentes utilisent leur propre comparaison de révision et transaction.
