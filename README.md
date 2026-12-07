# Ender DevTool

Profiler HTTP et barre de débogage, activés uniquement en développement local. Ce projet est autonome ; Doctrine est optionnel dans Php-Ender-DevToolDoctrine.

L'historique utilise le stockage sélectionné par l'application : MySQL, SQLite, JSON ou YAML. Paramètres et activation restent dans la configuration persistée. Les dépendances sont installées dans le squelette et les démonstrations HTTP ; la recette ender/devtool permet de les activer.

[Guide complet et adresses locales](../Php-Ender-Documentation/DEVTOOL.md) · [Recettes](../Php-Ender-Documentation/RECIPES.md)

Tests depuis Php-Ender-QualityAssurance :

    php vendor/bin/phpunit --configuration phpunit.xml --filter DevToolTest

L’interface complète, y compris la barre, est rendue par **OdysseyTE** à partir du dossier templates. Le contrôleur prépare uniquement les données des vues ; les tests vérifient le rendu Odyssey et l’échappement automatique.

La barre propose « Replier » puis « Ouvrir DevTool », à la souris ou au clavier (Entrée/Espace). Elle réserve un espace dans la page pour rendre le pied de page accessible jusqu'en bas. Le contrôle utilise les éléments HTML natifs `details`/`summary`, sans JavaScript, et s'ouvre par défaut à chaque navigation. Sur une fenêtre étroite, les liens de la barre défilent horizontalement.
