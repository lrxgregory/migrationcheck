# Diagnostic de migration vers PrestaShop 8 et 9

[English version](README.md)

Un module PrestaShop qui vous dit **ce qui va casser avant de mettre à jour votre boutique** : overrides, modules tiers, fichiers du cœur modifiés, base de données et version de PHP.

Il se lance depuis l'administration, au clic, et **ne modifie rien sur votre boutique**.

## Ce que vous obtenez

Le module affiche les niveaux restants pour votre boutique : dernière 1.7 (1.7.8.11), dernière 8 (8.2.9), dernière 9 (9.2.1). Choisissez-en un, et le rapport classe ce qu'il trouve :

| Groupe | Signification |
| --- | --- |
| **Casse la boutique** | À corriger avant la migration |
| **Overrides à déplacer dans un module** | Ils fonctionnent encore, mais aucun module ne les gère |
| **À vérifier sur une copie de la boutique** | Peut poser problème, un test est nécessaire |
| **Information** | Contrôles sans problème, ou qui n'ont pas pu être faits |

Chaque constat donne la raison et l'endroit où regarder.

## Ce qu'il vérifie

- **PHP :** votre version est-elle acceptée par le PrestaShop visé ?
- **Overrides :** quel module a installé chacun d'eux, lesquels ont été ajoutés à la main, et lesquels sont incompatibles avec la version visée.
- **Modules tiers :** fonctions, classes et hooks supprimés, classes incompatibles avec le cœur visé, compatibilité déclarée. Pour tous les modules : mises à jour commencées mais pas terminées.
- **Fichiers du cœur :** fichiers modifiés ou manquants, comparés à la liste officielle de votre version.
- **Base de données :** tables et colonnes du cœur manquantes, ajoutées ou modifiées, comparées à une installation neuve de votre version.
- **Thème :** vous prévient quand le thème n'est pas un thème par défaut.

## Installation

Nécessite PrestaShop 1.7.0 ou plus récent et PHP 5.6 ou plus récent.

1. Mettez le module dans un dossier nommé `glmigrationcheck`, puis compressez ce dossier en zip.
2. Dans l'administration, ouvrez **Modules > Gestionnaire de modules > Installer un module** et choisissez le zip.
3. Cliquez sur **Configurer**, puis choisissez un niveau.

Testé dans l'administration de PrestaShop 1.7.6.9 (PHP 5.6), 1.7.8.11 (PHP 7.4) et 8.2.9 (PHP 8.1). L'interface est en français et en anglais.

## Vie privée

- **Lecture seule :** aucun hook, aucun override, aucune table ajoutée. Seules la structure des tables et la liste des modules, des hooks et des thèmes des boutiques sont lues, jamais vos clients, vos commandes ou vos produits.
- **Aucune connexion vers l'extérieur :** le diagnostic ne télécharge rien et n'envoie rien. Les listes officielles des fichiers du cœur sont fournies avec le module, et tout est comparé sur votre serveur.
- **Rien n'est envoyé à l'auteur.** Le bouton « Contacter le support » ouvre votre messagerie avec un message prérempli (versions de PrestaShop et de PHP, nombre de points trouvés) : c'est vous qui l'envoyez, ou non. Le rapport se termine par un lien pour réserver un appel, que vous êtes libre d'ignorer.

## Limites

Ce rapport aide à préparer une migration, il ne remplace pas un test sur une copie de votre boutique.

- Le code est lu, pas exécuté : certains problèmes n'apparaissent que lorsque la boutique tourne.
- Un override compatible peut quand même se comporter autrement, car le code du cœur autour de lui a pu changer.
- Le code des modules publiés par PrestaShop n'est pas vérifié.
- Les nouvelles versions de vos modules ne sont pas recherchées : regardez dans le gestionnaire de modules et chez chaque éditeur.
- Les templates des thèmes personnalisés ne sont pas analysés, et les modifications faites à la main dans un thème par défaut ne sont pas détectées.
- Les fichiers ajoutés dans les dossiers du cœur ne sont pas signalés.
- Les fichiers du cœur et la base sont comparés jusqu'à PrestaShop 9.2.1. Pour une version sortie après, le rapport indique qu'ils n'ont pas été vérifiés : mettez le module à jour.
- Une quinzaine de tables ne sont pas couvertes (langues, boutiques, menu de l'administration, attributs, mouvements de stock…).
- 400 fichiers PHP au maximum sont lus par module, jusqu'à 500 Ko chacun. Le rapport indique ce qui a été laissé de côté.

## Contribuer

Les bugs et les fausses alertes sont bons à signaler : indiquez votre version de PrestaShop, le niveau visé et le constat. Pour comprendre le code ou proposer un changement, lisez [CONTRIBUTING.md](CONTRIBUTING.md) (en anglais).

## Licence

[OSL-3.0](LICENSE)

Module créé et maintenu par [Grégory Leroux](https://gregoryleroux.com), développeur PrestaShop freelance.
