# Graphiques du profileur

## Consulter une requête

En développement local, le lien `X-DevTool-Link`, le nom Ender DevTool dans la barre et le chemin dans l’historique ouvrent la vue d’ensemble. Son URL reste `/_devtool/<token>`, avec le préfixe défini par `devtool.path`. Chaque rubrique ajoute un segment à la même adresse. Changer de rubrique consulte le profil enregistré sans rejouer la requête.

| Segment | Informations disponibles | Accès depuis la barre |
| --- | --- | --- |
| `/request` | Méthode, chemin, noms des paramètres, type et tailles des corps, statut | Statut HTTP |
| `/timeline` | Performances, chronologie et mesures personnalisées | Durée |
| `/route` | Nom, motif, noms des paramètres et gestionnaire s’il a été mesuré | Routage |
| `/sql` | Requêtes masquées, provenance disponible, regroupement et durées | SQL |
| `/exceptions` | Classes, fichiers, lignes et appels sans arguments ni messages bruts | Exceptions |
| `/environment` | Version de PHP à la capture, date UTC et pic mémoire | Mémoire |

La vue d’ensemble affiche les versions enregistrées à la capture, ou « Non collecté » pour les anciens profils. La rubrique Environnement distingue les mesures enregistrées des réglages et versions actuels. Une valeur de zéro indique le nombre d’opérations **collectées**. Une base interrogée avant le démarrage du profileur peut donc apparaître avec zéro requête SQL.

L’adresse d’une rubrique inconnue ou désactivée renvoie HTTP 404, comme celle d’un profil absent ou expiré. Les préférences du navigateur contrôlent l’affichage. La vue d’ensemble et l’environnement restent accessibles. Le lien « Aller au contenu » permet de passer directement de la navigation au panneau actif.

## Lire les mesures

La chronologie est relative à la réception par le noyau HTTP. Elle montre le routage, l’appel du gestionnaire, le rendu via l’adaptateur Odyssey Web et les mesures SQL et personnalisées dont le début a été capturé. Les opérations imbriquées se chevauchent. Les rendus qui contournent l’adaptateur ne sont pas instrumentés. Les anciens profils ne reçoivent pas de début fictif. Sans les points de mesure détaillés du noyau, DevTool mesure la phase HTTP globale et affiche les opérations instrumentées séparément. La phase globale commence à la réception de la requête ; elle n’inclut pas le démarrage du noyau.

Le graphique SQL classe au plus cinq groupes par durée maximale, avec le nombre d’exécutions et la durée cumulée parmi les mesures collectées. Le pont Doctrine reste optionnel. Les valeurs et paramètres ne sont pas ajoutés aux profils, et les limites de rétention et de collecte s’appliquent toujours.

Sur une base MySQL ou SQLite existante, la chronologie persistée devient disponible après vérification de `devtool:storage` puis, sur accord, exécution de `devtool:storage --execute`. Cela ajoute les tables facultatives `devtool_span_timing` et `devtool_profile_versions` si le reste du schéma est déjà en place. Sans elles, l’historique reste consultable, mais les débuts d’opérations et les versions peuvent ne pas être enregistrés. Aucune mise à jour de schéma n’est faite depuis une requête HTTP ; aucune purge d’historique n’est nécessaire.

## Chronologie interactive

Apache ECharts est une dépendance npm de développement pour la première version. Recréer le fichier autonome avec `npm ci` puis `npm run build` dans DevTool. Le fichier compilé et ses notices restent livrés avec le paquet PHP. Le serveur n’a besoin ni de npm ni d’un CDN. Seule la page Performances d’un profil comportant des opérations horodatées charge le script local et autorise son exécution via la CSP.

Le graphique combine le type d’opération et un seuil de durée en millisecondes, borne incluse. Le zoom change la fenêtre de temps. La sélection permet de lire le détail au clavier. « Réinitialiser » restaure le graphique entier. Les filtres laissent le tableau complet et ses tracés SVG accessibles, y compris sans JavaScript. Les durées dépourvues de début connu restent dans les tableaux.

## Provenance des opérations

Le routage conserve le nom et le motif déclarés, sans valeurs de paramètres. Le chargeur d’Application mesure la classe et la méthode réellement appelées. Les gestionnaires anonymes sont identifiés comme tels. L’adaptateur Odyssey enregistre le nom relatif du template, pas les variables transmises ni un chemin absolu.

Le middleware Doctrine peut recevoir un identifiant logique de source (par exemple `cms` ou `configuration`). Sans identifiant, le profileur affiche le contexte du contrôleur ou du rendu quand il est instrumenté ; sinon il indique « Provenance non instrumentée ». Il ne devine jamais la source à partir des noms de tables. Ne pas fournir de DSN, de mot de passe ni d’identifiant de compte comme étiquette. Les requêtes exécutées avant le démarrage du profileur ne sont pas collectées.

## Préférences du profileur

La page `/_devtool/settings` règle l’affichage par navigateur et par application : DevBar (si autorisée par la configuration du projet), nombre de profils à afficher, panneaux de la fiche, largeur et thème partagé avec la DevBar. La collecte et la rétention restent dans la configuration du projet ; raccourcir la liste affichée n’efface rien. La remise à zéro ne fait qu’oublier les préférences du navigateur.
