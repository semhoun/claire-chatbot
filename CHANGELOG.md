# Changelog

Tous les changements notables de ce projet seront documentés dans ce fichier.

Le format est basé sur [Keep a Changelog](https://keepachangelog.com/fr/1.0.0/),
et ce projet adhère à [Semantic Versioning](https://semver.org/lang/fr/).

## [Unreleased]

## [2.4.2] - 2026-12-27

### Added
- **Maintenance Redis** : `redis:cleanup` recense les anciens états de génération sans expiration. La commande simule les changements par défaut et n’ajoute les expirations vérifiées qu’avec `--apply`.

### Changed
- **Rétention Redis** : par défaut, les états de génération terminés et les erreurs résolues expirent après 2 jours. Les marqueurs de suppression sont conservés au moins 7 jours après confirmation.
- **File de traitement** : après 48 heures, les jobs sans bail valide passent en file d’échec. Les workers les purgent 7 jours après résolution, avec leurs références dans la file.

### Fixed
- **Déduplication du chat** : les clés de soumission expirent après 2 jours, même si le job se termine en échec définitif. La récupération périodique ne recrée plus les états de génération expirés.

## [2.4.1] - 2026-12-26

### Added
- **Suivi de l’OCR** : les métriques OpenTelemetry indiquent le nombre de requêtes distantes, leur durée, les pages envoyées et les catégories d’erreur, sans enregistrer le contenu des documents.
- **PDF scannés dans le RAG** : Mistral OCR peut convertir les PDF en Markdown. Désactivée par défaut, cette option (`MISTRAL_OCR_ENABLED=true`) transmet le document complet au fournisseur configuré, avec facturation par page.
- **Bibliothèque d’avatars** : les administrateurs peuvent importer des fichiers PNG, JPEG ou WebP (1 Mio maximum), agrandir les aperçus et partager un portrait entre plusieurs assistants. La galerie affiche le nombre d’utilisations et permet de supprimer les images inutilisées.

### Changed
- **Affichage du chat** : sur ordinateur, le chat reste centré avec une largeur maximale de 1 024 px et une bordure extérieure deux fois plus épaisse. Le choix de largeur et le mode plein écran ont été supprimés.
- **Messages** : les bulles de l’utilisateur et de l’assistant occupent au maximum 85 % de la largeur disponible, sur ordinateur, sur mobile et dans le widget.
- **Options du chat** : une infobulle présente désormais l’aide sur la mémoire sémantique.
- **Mémoire sémantique** : Claire détecte automatiquement la taille des vecteurs sans appel supplémentaire au fournisseur. Laissez `SEMANTIC_MEMORY_DIMENSIONS` à `0` ou omettez la variable pour utiliser ce mode. Un entier positif conserve la validation stricte.
- **Configuration OCR** : au démarrage, Claire vérifie les limites de taille et de pages des PDF. Si l’OCR distant est activé, elle exige aussi une clé, un modèle et une URL HTTPS.
- **Import de PDF** : Poppler extrait désormais le texte localement par défaut. Claire vérifie la taille et le nombre de pages avant tout envoi à l’OCR (limites configurables de 20 Mio et 200 pages par défaut). Utilisez la nouvelle image Docker ou installez `poppler-utils` hors Docker, même si l’OCR est activé.
- **Migration des avatars** : `./console migrations:migrate` reprend automatiquement les portraits intégrés et tente de télécharger les anciennes images distantes. Sauvegardez la base et le volume ensemble et vérifiez les droits d’écriture sur `DATA_PATH/avatars`. L’éditeur signale les portraits à remplacer en cas d’échec.
- **Choix de l’assistant** : dans le chat, le widget et la mini-application Telegram, la liste affiche uniquement le nom de chaque assistant, sans son type.

### Fixed
- **Aperçu des thèmes** : l’éditeur affiche désormais le fond du thème autour du chat, avec la même bordure extérieure que dans l’application.
- **Connexion au chat** : sous Docker, la vérification des droits toutes les 15 secondes n’interrompt plus le flux de réponses lorsque la session est valide.
- **Détection des fichiers** : les deux parcours d’import RAG utilisent le type détecté dans le contenu du fichier pour choisir la conversion, même si le navigateur indique un type générique.
- **Indexation RAG** : si la reconstruction de l’index échoue pendant un import, Claire conserve l’index précédent et tente de supprimer les données de l’import incomplet.
- **Appels d’outils** : lorsqu’un outil optionnel est indisponible ou qu’un appel échoue de façon récupérable, Claire peut utiliser les autres outils et poursuivre sa réponse. Le chat et le widget distinguent les échecs des interruptions volontaires, en direct comme dans l’historique ([#5](https://github.com/semhoun/claire-chatbot/issues/5)).

### Security
- **Avatars** : le chat, le widget et Telegram chargent les portraits depuis Claire, sans contacter les anciens hébergeurs. Seuls les portraits associés à un assistant actif sont accessibles sans authentification.
- **Confidentialité** : les outils de Claire ne transmettent plus les messages d’exception bruts au modèle. En cas d’échec de la génération d’une image, les journaux d’erreur ComfyUI n’incluent plus le texte de la demande.

## [2.4.0] - 2026-12-25

### Added
- **Administration des addons** : depuis le site principal, les administrateurs peuvent créer, modifier et désactiver les assistants et les workflows ComfyUI. La suppression exige la saisie du slug dans une boîte de dialogue et reste bloquée si un compte, une session Telegram ou la configuration utilise encore l’addon.
- **Éditeur d’assistants** : les instructions et les messages d’accueil disposent d’un aperçu Markdown. Une liste permet de choisir un thème actif ou de conserver le thème par défaut.
- **Éditeur de workflows ComfyUI** : la coloration syntaxique met en évidence les variables `{{PROMPT}}` et `{{SEED}}`. L’éditeur signale les erreurs de syntaxe pendant la saisie et permet de formater le JSON en un clic sans modifier les valeurs du graphe.
- **Thèmes partagés** : les administrateurs peuvent comparer les miniatures du catalogue et voir quels assistants utilisent chaque thème. L’éditeur permet de régler les couleurs, les dégradés et les variantes dans un formulaire ou en JSON, avec un aperçu interactif du chat et du widget.
- **Clonage des addons** : depuis le catalogue, les administrateurs peuvent créer une copie inactive d’un assistant, d’un workflow ComfyUI ou d’un thème. Un assistant cloné conserve la référence au thème partagé.
- **Brouillons** : après réauthentification, le même administrateur peut retrouver sa saisie dans le même onglet pendant 30 minutes. En cas de conflit, une boîte de dialogue demande confirmation avant d’abandonner les modifications.
- **Assistant documentaire** : ce mode recherche automatiquement les passages pertinents dans les documents actifs de l’utilisateur. Le mode **Assistant polyvalent** choisit ses outils selon la demande.
- **Accès administrateur** : le site vérifie le groupe OpenID Connect au chargement et tente une vérification silencieuse après restauration de session ou expiration du droit. L’accès est limité à 15 minutes par preuve. Les traces OpenTelemetry indiquent le motif de la décision sans exposer les groupes ni les jetons.
- **Connexion au chat** : dans le navigateur et la PWA, Claire distingue les problèmes de connexion des erreurs du serveur et propose de réessayer si le chargement échoue. Si la réception d'un message reste incertaine après 10 secondes, Claire vérifie la connexion sans interrompre l'envoi ni renvoyer le message.

### Changed
- **Historique des conversations** : Claire enregistre uniquement les messages ajoutés ou modifiés au lieu de réécrire toute la conversation. Le contexte du modèle, l’historique affiché et les archives conservent chacun leur ordre et leur contenu.
- **Stockage relationnel** : les préférences des comptes, les sessions et les envois Telegram, les paramètres des addons, les destinataires des notifications et les sources de la mémoire sémantique disposent désormais de colonnes ou de tables dédiées.
- **Thèmes en base** : la migration importe les six thèmes fournis et les thèmes YAML locaux, puis convertit les personnalisations des assistants en thèmes indépendants. Modifier un thème partagé change le rendu de tous ses assistants au prochain chargement. Pour personnaliser un seul assistant, clonez le thème et affectez-lui la copie.
- **Catalogue en base** : tous les assistants, y compris Claire et Einstein, et les workflows ComfyUI sont désormais modifiables sans redémarrage. Les assistants existants restent polyvalents. `DEFAULT_BRAIN` définit l’assistant par défaut (`claire` si non renseigné).
- **Environnement Docker** : les images de compilation et d'exécution utilisent FrankenPHP 1.14.2 sur Debian Trixie et suivent les mises à jour correctives de PHP 8.6.
- **Dépendances** : mise à jour des paquets Composer et npm, notamment Neuron AI, Slim, Symfony, Vue et Vite. Rector cible désormais PHP 8.6 et ses règles de modernisation ont été appliquées au code serveur.

### Fixed
- **Administration** : correction de l’erreur qui empêchait de modifier ou de supprimer un addon ou un thème partagé.
- **CORS** : le serveur répond désormais aux requêtes de prévalidation `OPTIONS` avec le statut HTTP 204 au lieu de renvoyer une erreur interne.
- **Choix indisponible** : le chat web, le widget et Telegram demandent de choisir un autre assistant ou workflow sans masquer l’historique. Une demande en attente ne bascule plus vers un autre addon, même si le même slug est recréé.
- **Image Docker** : les extensions PHP Redis `6.4.0` et OpenTelemetry `1.5.0` sont compilées directement depuis leurs archives pour éviter l'échec de la construction en l'absence de la commande `pecl`.

### Migration
- **PHP 8.6 minimum** : hors Docker, mettez à jour PHP avant de lancer `composer install`. Avec Docker, reconstruisez l'image et recréez les conteneurs applicatifs.
- **Migration SQL requise** : suspendez les nouvelles demandes, laissez finir les travaux en cours et arrêtez toutes les écritures. Sauvegardez la base et les anciens fichiers d’addons avant de lancer `./console migrations:migrate`. La migration `20261225120000` transfère les données. La suivante (`20261225120001`) vérifie le transfert avant de supprimer les anciennes colonnes JSON.
- **Déploiement** : déployez ensemble le frontend, le serveur HTTP et le service SSE. Redémarrez les workers avec la nouvelle version avant de rétablir le trafic.
- **Fichiers YAML** : les migrations installent six assistants et deux workflows officiels. Les variantes locales ne sont pas importées, même à slug identique. Retirez les montages dédiés aux addons et recréez vos variantes depuis l’administration. Voir la [procédure de bascule](README.md#bascule-vers-les-addons-sql).
- **OpenID Connect** : renseignez `OPENID_ADMIN_GROUP` avec l’identifiant exact du groupe présent dans l’ID token. Adaptez si nécessaire `OPENID_GROUPS_CLAIM` (par défaut `groups`) et `OPENID_GROUPS_SCOPE`. Sans groupe configuré, l’administration reste désactivée.

## [2.3.1] - 2026-12-18

### Changed
- **Mémoire de conversation** : Claire transmet la mémoire longue durée au modèle comme contexte, séparément des consignes système, sans l'ajouter à l'historique des messages.
- **Environnement Docker** : les images de compilation et d'exécution passent à FrankenPHP 1.14.2 sur Debian Trixie et suivent les mises à jour correctives de PHP 8.5 publiées par FrankenPHP.

### Fixed
- **Historique du chat** : les messages marqués comme internes restent masqués, y compris dans les anciennes conversations, sans dépendre des balises `[OC]`.
- **Telegram** : les mentions littérales de `[OC]` ne sont plus supprimées des réponses ni des légendes.

### Migration
- Aucune migration SQL. Avant de mettre à jour les workers, laisser se terminer les envois Telegram en cours : la reprise d'une réponse contenant `[OC]` pourrait renvoyer des fragments déjà livrés.

## [2.3.0] - 2026-12-02

### Added
- **Chargement du chat** : une bulle « Chargement de la conversation… » s'affiche dans le fil en attendant les premières données. Le message d'accueil de l'assistant apparaît ensuite directement dans la conversation, sans écran intermédiaire.
- **Ton de lecture automatique** : sur le Web, dans le widget et sur Telegram, Claire peut adapter le ton au texte sans changer de voix. Cette option est désactivée par défaut. Si aucun ton ne se dégage ou que le modèle ne répond pas à temps, la lecture continue normalement.

### Changed
- **Chat web et widget** : sur les petits écrans, le champ de saisie occupe sa propre ligne et les commandes restent visibles pendant la frappe. Les réponses longues sont plus aérées et les titres Markdown plus faciles à distinguer, dans les six thèmes.
- **Lecture du fil** : le défilement automatique ne ramène plus en bas pendant la relecture. Le bouton « Revenir au dernier message » permet de reprendre le suivi.
- **Mini-app Telegram** : les réglages suivent le thème du client Telegram, même lorsqu'il change pendant l'utilisation. Les sélecteurs sont accessibles au clavier, affichent le nombre de choix et signalent les options à faire défiler. Le panneau est arrondi sur les quatre coins.
- **Voix françaises** : la synthèse passe à Voxtral 3 avec quatre voix au choix : Marie (par défaut), Manon, Lea et Camille. Les anciennes préférences Marie restent reconnues, sans intervention de l'utilisateur.
- **Environnement Docker** : les images de compilation et d'exécution utilisent FrankenPHP 1.14.0 avec PHP 8.5.13 sur Debian Trixie. La compilation utilise Caddy 2.11.9, Node.js 24.23.0 et Composer 2.11.3.
- **Dépendances** : mise à jour des paquets Composer et npm, dont Symfony 8.2, Doctrine ORM 3.8 et Vite 8.4. Le modèle Compose utilise Redis 7.4.12, OTel GUI 3.2.0 et, en option, MariaDB 11.8.10.

### Fixed
- **Navigation au clavier** : le focus entre dans le menu en pleine page à l'ouverture et revient à son bouton à la fermeture. Les panneaux indiquent leur état ouvert ou fermé.
- **Brouillons et dictée** : une confirmation protège la saisie et les pièces jointes avant leur abandon ou leur remplacement. La dictée n'écrase plus le texte saisi et la touche Entrée n'envoie pas de message pendant une composition IME.
- **Appels d'outils** : les points de chargement restent dans la bulle de réponse, même avant l'arrivée du texte.
- **Thèmes du chat web et du widget** : le bouton de menu, les autres commandes secondaires et les horodatages des réponses suivent désormais la palette des thèmes `dark`, `neon` et `romantic`. Les voiles des panneaux et des dialogues sont aussi adaptés à `neon`.
- **Contraste de la saisie** : le texte indicatif « Votre message… » utilise la couleur de texte secondaire du thème actif, sans atténuation par le navigateur.
- **Réglages Telegram** : une indication s'affiche pendant le chargement et l'enregistrement. Si le chargement échoue, un bouton permet de réessayer. Un réglage n'est mis à jour qu'après confirmation de son enregistrement.
- **Avatars Telegram** : l'avatar SVG de Thanos s'affiche correctement dans la liste des assistants et après sélection. Une icône par défaut remplace les images qui ne se chargent pas.
- **Messages vocaux Telegram** : lorsqu'un envoi reprend, les segments déjà confirmés ne sont pas renvoyés et les segments restants gardent la voix et le ton choisis.
- **Synthèse vocale via LiteLLM** : Claire accepte désormais l’audio renvoyé directement par le proxy, sans modifier la compatibilité avec l’API Mistral utilisée en direct.
- **Export PDF** : une taille de page CSS nulle ou négative conserve le message d'erreur sur la zone imprimable après la mise à jour de mPDF.

### Migration
- Remplacer `OPENAPI_MODEL_SUMMARY` par `OPENAPI_MODEL_MINI` pour configurer le modèle commun aux résumés, à la mémoire et au choix du ton.
- Pour les déploiements qui personnalisent l'audio, mettre à jour ensemble le modèle de synthèse, le catalogue et la voix par défaut. Les clients de l'API TTS et de `generate_speech` doivent remplacer tout identifiant `fr_marie_*` retiré du catalogue. Le ton automatique s'active avec `MISTRAL_AUDIO_CHAT_EMOTION_ENABLED=true`.
- Aucune nouvelle migration SQL.

## [2.2.4] - 2026-11-19

### Fixed
- **Démarrage en production** : remplacement de la factory fléchée de configuration des sessions par une closure classique pour éviter que PHP-DI interprète l'argument nommé `namespace:` comme une déclaration de namespace et perde les imports des factories suivantes ; correction de l'erreur fatale lors de la résolution de l'EntityManager Doctrine
- **Tests** : ajout d'un test du conteneur DI compilé couvrant les configurations de session et HTTP ainsi que les dépendances Doctrine

### Migration
- Déployer l'image corrigée en recréant le conteneur ; le cache DI est généré au démarrage, pas pendant le build Docker. Si le cache est conservé par un montage personnalisé, supprimer `var/cache/container/CompiledContainer.php` avant de redémarrer les processus
- Aucune nouvelle migration SQL

## [2.2.3] - 2026-11-11

### Added
- **Lecture vocale** : commande pause/reprise distincte de l'arrêt, conservant la position du segment courant et les segments suivants dans les interfaces normale et embarquée
- **Sessions HTTP** : consultation de l'état via `GET /auth/status` et renouvellement via `POST /auth/refresh`, sans prolonger l'inactivité ; échéances d'expiration et date de renouvellement transmises par le serveur
- **Configuration** : fenêtre de renouvellement configurable via `SESSION_REFRESH_BEFORE_EXPIRE` (3 600 secondes par défaut) et intervalle minimal via `SESSION_REFRESH_MIN_INTERVAL` (30 secondes par défaut)

### Changed
- **Authentification** : migration vers `semhoun/slim-session`, avec sessions serveur Redis sous bail, JWT de référence de 24 heures, inactivité de 24 heures et limite absolue de sept jours ; les restaurations remember restent bornées par leur échéance initiale
- **Client web et widget** : envoi obligatoire du credential sous la forme `X-Claire-Auth: Bearer <token>`, renouvellement planifié depuis `tokenRefreshAt` plutôt que par décodage local du JWT, stockage normal versionné et credential du widget conservé uniquement en mémoire
- **Traitements longs** : libération du bail de session avant les appels audio, la reconstruction mémoire, l'indexation RAG et les traitements de fichiers, sans modifier les snapshots des jobs ni les sessions Telegram

### Fixed
- **Résumés** : suppression de l'appel obsolète à `Summary::getUserChatHistory()` après une réponse ; validation du JSON, des types et des longueurs avant toute écriture, sans écraser les titres et résumés existants lorsque le modèle renvoie une réponse invalide
- **Mémoire longue durée** : détection des mises à jour concurrentes entre conversations et pendant une reconstruction ; une synthèse périmée n'écrase plus la mémoire récente et son résumé est annulé dans la même transaction, sans maintenir de transaction SQL pendant l'appel au modèle
- **Outils web** : les URL invalides ou bloquées et les erreurs HTTP/réseau deviennent des résultats d'outil récupérables sous Neuron AI 4, afin que l'assistant puisse poursuivre sa réponse ; les contrôles SSRF et la propagation des erreurs inattendues sont conservés
- **Génération vocale** : erreurs terminales explicites lorsqu'un worker ne peut pas traiter une demande acceptée ; aucune génération automatique annoncée lorsque l'audio est désactivé ou indisponible
- **Textes audio** : comptage Unicode et limite de 4 096 caractères par appel au fournisseur ; les longues réponses du chat sont nettoyées puis découpées aux frontières de phrase ou de mot et traitées par plusieurs jobs, sans troncature silencieuse. Limites de protection de 4 Mio de texte brut avant normalisation et de 256 segments par demande
- **Lecture segmentée** : regroupement des résultats audio par demande et lecture dans l'ordre, même si les jobs terminent dans le désordre ; doublons ignorés et segments tardifs rejetés après erreur, nouvelle tentative ou changement de conversation
- **Continuité audio** : une coupure temporaire SSE n'interrompt plus la lecture des segments déjà entièrement reçus ; les demandes partielles restent abandonnées et un refus d'autorisation arrête toujours la lecture
- **Diagnostic audio** : traces par demande et segment avec index, nombre de segments, longueur du texte, taille audio et résultat de publication, sans enregistrer le texte ni les données audio
- **Fichiers audio** : les MP3 générés et identifiés par le serveur sont servis en lecture intégrée avec leur type `audio/mpeg`, en conservant les en-têtes de sécurité et les contrôles d'accès
- **Déconnexion** : révocation serveur de la session courante, y compris pour le widget sans cookie remember ; un credential déjà rejeté ne bloque plus une nouvelle tentative explicite de nettoyage du cookie
- **Renouvellement concurrent** : priorité à la déconnexion sur les refreshs en cours, regroupement des demandes simultanées et rejet des réponses tardives pour empêcher le rétablissement d'une session invalidée, sans rejeu automatique des opérations métier

### Security
- **Sessions** : l'authentification exige une session serveur vivante et un secret de vérification correspondant au JWT ; aucune émission de nouveau credential après échec de sauvegarde ou conflit de bail
- **Fichiers et streaming** : capacités limitées à 300 secondes et aux échéances de leur session d'origine, du JWT entrant et du remember éventuel ; revalidation de la session et des autorisations des flux SSE, y compris pour les widgets sans remember

### Migration
- Déployer ensemble dépendances Composer, frontend/embed, HTTP, daemon SSE et workers ; fermer les anciens flux, régénérer les caches DI/routes et redémarrer les processus longs
- Reconnexion obligatoire des utilisateurs et intégrateurs : anciens JWT, remember et credentials locaux non convertis ; utiliser le préfixe `Bearer` et remplacer les appels `GET /auth/refresh` par `POST /auth/refresh`
- Redis reste indispensable à l'authentification ; le nouveau stockage de sessions utilise un namespace isolé par déploiement. Ne pas purger globalement Redis et laisser expirer les anciens remember
- Aucune nouvelle migration SQL ; une erreur réseau de logout ne confirme pas la révocation, même si le credential local a été effacé
- Pour la lecture vocale segmentée, livrer ensemble HTTP, workers et frontend/embed, puis recharger les interfaces ouvertes ; les anciens jobs audio déjà en queue conservent leur nettoyage de texte

## [2.2.2] - 2026-11-05

### Changed
- **Moteur IA** : mise à jour vers Neuron AI 4.1, avec adaptation de la gestion du contexte et de la mémoire courte pour préserver l'historique visible lors de la synthèse des anciens échanges
- **Calculs** : les agents utilisent désormais l'outil `evaluate`, capable de calculer une expression complète, à la place des outils arithmétiques séparés
- **Dépendances** : mise à jour des bibliothèques PHP et frontend, notamment Guzzle 8 et le client Telegram, et reconstruction du widget embarqué

### Fixed
- **Arrêt des générations** : un échange explicitement arrêté reste une limite valide dans l'historique ; l'envoi suivant ne déclenche pas la réparation automatique de cet échange par Neuron AI, pour les agents classiques comme pour le RAG
- **Agents personnalisés** : conservation des blocs d'instructions système et de leurs indicateurs de cache lors du remplacement du nom utilisateur, sans modifier les instructions configurées

### Migration
- PHP **8.5.12 minimum** est désormais requis ; mettre à jour le runtime avant d'installer les dépendances
- Aucune nouvelle migration SQL depuis 2.2.1 ; déployer les dépendances et les bundles frontend/embed à jour, vider le cache compilé et redémarrer les processus web, SSE et workers

## [2.2.1] - 2026-10-01

### Added
- **Observabilité** : suivi des exécutions SQL applicatives dans OpenTelemetry, avec durée et texte des requêtes, et limite configurable via `SQL_OBSERVABILITY_MAX_QUERY_TEXT_BYTES` (16 384 octets par défaut)
- **Observabilité** : corrélation des requêtes HTTP, des traitements en queue et des accès SQL, y compris lors des nouvelles tentatives et de la maintenance des workers

### Changed
- **Observabilité** : activation du suivi SQL avec la configuration OpenTelemetry globale, sans instrumentation Doctrine supplémentaire ; les paramètres liés et les résultats SQL ne sont pas inclus dans les traces
- **Maintenance** : coordination entre workers pour éviter les balayages simultanés et conserver la progression de la récupération des conversations et des jobs en échec

### Fixed
- **Conversations et Telegram** : correction de l'injection du dispatcher de queue dans les traitements des nouveaux messages
- **Thèmes et streaming** : fiabilisation du chargement des thèmes et de la validation des autorisations SSE

### Migration
- Aucune nouvelle migration SQL depuis 2.2.0 ; renouveler les processus web et les workers après déploiement
- Le suivi SQL est actif lorsque `OTEL_PHP_AUTOLOAD_ENABLED=true`, sauf si `OTEL_SDK_DISABLED=true`, et reste soumis au sampling et aux exporteurs configurés ; vérifier les accès et la rétention des traces, car les littéraux et commentaires SQL peuvent contenir des données sensibles. Voir les [consignes de suivi SQL](README.md#traces-sql)

## [2.2.0] - 2026-09-30

### Added
- **Arrêt des générations** : arrêt coopératif durable, activé par défaut avec `CLAIRE_STOP_ENABLED=true` ; bouton **Arrêter** à la place de l'envoi dans le web et le widget, route authentifiée `POST /brain/stop` ciblant une génération précise et commande Telegram `/stop`, y compris avant le démarrage du traitement
- **Arrêt des générations** : conservation du message utilisateur et du texte partiel validé après confirmation de l'état `stopped`, sans audio automatique ni indexation sémantique ; un outil déjà lancé peut terminer et ses effets externes ne sont pas annulés
- **Mémoire sémantique** : rappel d'extraits des autres conversations du même utilisateur, partagé entre agents et distinct de la synthèse textuelle long terme ; activation serveur facultative et consentement utilisateur explicite dans le web, le widget et la Mini-App
- **Mémoire sémantique** : indexation asynchrone des nouveaux échanges réussis, reprise des extraits en attente par les workers et effacement dédié avec invalidation SQL immédiate puis purge physique différée ; stockage local séparé du RAG, sans réindexation automatique des anciens échanges
- **Tests** : couverture de la compatibilité Neuron v3/v4, des arrêts et de leur récupération, du consentement et de la suppression des sources sémantiques, ainsi que des parcours web, widget et Telegram

### Changed
- **Moteur IA** : migration vers Neuron AI 4, verrouillé en `4.0.0`, avec adaptation des agents, outils, middlewares, événements d'observabilité et du stockage d'historique
- **Historique** : ajout du transcript canonique `stored_messages` avec protection contre les écritures obsolètes ; checkpoints v2 incluant ce transcript, tout en conservant la récupération des checkpoints v1 et la lecture des anciens index RAG `.store`
- **Telegram** : refus des webhooks sans `TELEGRAM_WEBHOOK_SECRET` lorsque l'arrêt coopératif est activé ; `TELEGRAM_BOT_USERNAME` permet de reconnaître `/stop@nomdubot`
- **Confidentialité** : les extraits rappelés sont traités comme des données non fiables ; désactiver la mémoire sémantique suspend le rappel et les nouvelles écritures sans effacer les extraits existants, tandis que les purges restent actives

### Fixed
- **API** : correction de l'injection du paramètre `submissionId` dans `GET /brain/turn/{submissionId}` pour consulter le résultat durable d'un envoi
- **Thèmes** : contraste des boutons secondaires corrigé dans le preset `light`, y compris au survol

### Migration
- Appliquer `./console migrations:migrate --no-interaction` en maintenance : `Version20260930000000` à `Version20260930000300` ajoutent le transcript canonique, les demandes d'arrêt, le registre sémantique et les cibles d'arrêt Telegram ; depuis 2.1.1, appliquer aussi `Version20260917000000` pour le journal des tours
- Sauvegarder SQL, Redis et les fichiers, suspendre les soumissions et arrêter les anciens workers ; déployer ensemble code, dépendances Composer, bundles frontend/embed, HTTP et daemon SSE, sans mélanger des workers Neuron v3 et v4
- Garder explicitement `CLAIRE_STOP_ENABLED=false` et `SEMANTIC_MEMORY_ENABLED=false` pendant la bascule ; les migrations restent obligatoires même avec ces options désactivées. Après vérification, réactiver l'arrêt et republier le menu Telegram avec `./console telegram:set-commands`
- La mémoire sémantique reste désactivée par défaut : configurer `OPENAPI_MODEL_EMBED` et la dimension exacte `SEMANTIC_MEMORY_DIMENSIONS` avant d'activer `SEMANTIC_MEMORY_ENABLED`. Le consentement utilisateur reste nécessaire et les extraits ainsi que les requêtes de rappel sont transmis au fournisseur d'embeddings
- La migration du transcript canonique est irréversible ; après de nouvelles écritures v4, ne pas revenir simplement aux dépendances v3. Voir la [procédure de bascule Neuron AI 4](README.md#bascule-neuron-ai-4)

## [2.1.2] - 2026-09-17

### Added
- **Conversations** : journal SQL durable `chat_turn` avec checkpoints de l'historique pour les tours web, les messages d'ouverture et les générations Telegram ; route authentifiée `GET /brain/turn/{submissionId}` pour consulter le résultat d'un envoi
- **Maintenance** : récupération des tours interrompus par les workers et via `chat:maintenance --recover`, en simulation par défaut, sans relancer le modèle ni les outils
- **Fichiers** : commande `files:purge-orphans` pour nettoyer les lignes et fichiers physiques orphelins, avec simulation par défaut, ancienneté minimale configurable de 24 heures et confirmation `--writers-stopped` obligatoire avec `--apply`
- **PDF** : limite de pages configurable `PDF_MAX_PAGES`, fixée à 100 par défaut et contrôlée pendant le rendu
- **Tests** : couverture des checkpoints et de la récupération, de la migration SQL, de la purge des fichiers, des garde-fous PDF et des régressions du chat web et embarqué

### Changed
- **PDF** : davantage de liberté de mise en page HTML/CSS, normalisation des formats de page nommés, conservation des marges nulles et ajout de la police de substitution Symbola dans l'image Docker
- **PDF** : validation de la surface imprimable, du contenu UTF-8 et de sa taille ; refus des ressources distantes, chemins locaux arbitraires, SVG et ressources CSS externes, avec images raster résolues uniquement via les marqueurs de fichiers Claire

### Fixed
- **Conversations** : restauration de l'historique antérieur après échec ou interruption récupérable ; conservation des succès déjà enregistrés en SQL même si une notification ultérieure échoue, et protection contre la résurrection de conversations supprimées
- **Chat** : retrait des messages du tour échoué après confirmation du rollback et récupération du brouillon et de ses pièces jointes sans écraser une nouvelle saisie ; corrélation des envois par `submissionId` dans le web et le widget
- **Streaming** : conservation des bulles de conversation pendant les appels d'outils et les mises à jour de l'historique
- **Fichiers générés** : traitement des marqueurs tronqués dans les liens de téléchargement et suppression des boutons de téléchargement dupliqués sur les liens PDF libellés

### Migration
- Appliquer `Version20260917000000` avec `./console migrations:migrate --no-interaction` avant de reprendre les traitements : création de `chat_turn` et ajout de `revision` et `current_turn_id` à `chat_history`
- Sauvegarder les données, suspendre les traitements et déployer ensemble backend, frontend/embed, daemon SSE et workers ; reconstruire les bundles pour une installation depuis les sources
- La restauration d'un tour ne supprime pas les fichiers produits et n'annule pas les effets externes des outils ; les anciennes tentatives sans checkpoint fiable ne sont pas rétroactivement restaurables
- Pour la purge des fichiers, arrêter réellement tous les producteurs pendant l'opération : `--writers-stopped` ne pose aucun verrou et n'arrête aucun processus

## [2.1.1] - 2026-09-14

### Added
- **SSE** : daemon ReactPHP dédié dans `App\Sse\` servant `/brain/stream`, lancé par la nouvelle commande console `sse:serve` (alias `sse`) et supervisé dans l'image Docker, avec backend Slim interne authentifié par le secret `SSE_INTERNAL_SECRET`
- **SSE** : limites de charge configurables `SSE_DURATION`, `SSE_CHECK_INTERVAL`, `SSE_KEEPALIVE`, `SSE_HTTP_TIMEOUT`, `SSE_MAX_CONNECTIONS`, `SSE_MAX_HTTP_REQUESTS`, `SSE_MAX_REDIS_COMMANDS`, `SSE_MAX_PENDING_EVENTS`, `SSE_MAX_CLIENT_BUFFER`, `SSE_MAX_GLOBAL_BUFFER`, `SSE_WRITE_TIMEOUT` et `SSE_SHUTDOWN_TIMEOUT`, validées au démarrage
- **SSE** : services `SseAccess` et `SseAuthorization` pour le contrôle d'accès aux flux, et `ChatSnapshot` pour l'état initial des conversations
- **SSE** : listeners `SSE_LISTEN` (`127.0.0.1:8081`) et `SSE_BACKEND` (`http://127.0.0.1:8082`) configurables
- **Agents** : exemples `thanos` (thème `dark`) et `waifu` (thème `romantic`) distribués dans l'image Docker ; l'exemple `coach` utilise le preset `energy`
- **Tests** : couverture du daemon SSE et de sa commande console, de l'autorisation interne et des régressions frontend sur les bulles d'outils et les URL d'images en streaming

### Changed
- **SSE (architecture)** : le flux `/brain/stream` est retiré de `BrainController` et servi par le daemon ReactPHP ; l'entrypoint Docker génère un `SSE_INTERNAL_SECRET` aléatoire à chaque démarrage, partagé entre processus sans être écrit sur disque ni journalisé ; transport Redis Pub/Sub sans persistance ni rejeu `Last-Event-ID`
- **Thèmes** : le preset `energy` devient un thème clair orange sur fond crème ; contrastes et lisibilité renforcés de `cyberpunk`, ajout des métadonnées de bulles reçues dans `light`
- **PWA** : couleurs du manifeste et du shell adaptées à la nouvelle identité visuelle
- **Bootstrap** : la configuration frontend est préparée avant le dispatch du job de conversation, et un slug d'agent de session invalide retombe sur l'agent par défaut
- **Agents** : nettoyage des exemples distribués (`calliope`, `coach`), sans CSS hérité

### Fixed
- **Chat** : suppression des bulles de réponse d'outil dupliquées, avec état de génération affiné (`generationMessageId`) et filtrage des événements SSE obsolètes
- **Streaming** : les URL de fichiers générés incomplètes (`@@GENERATED@@...`) ne sont plus exposées en `src`/`href` pendant le streaming, avant leur résolution finale
- **Écrans publics** : contraste des boutons SSO et d'erreur corrigé avec les variables d'accent dédiées

### Migration
- Le script `bin/sse` est supprimé : lancer le daemon avec `./console sse:serve`. Hors Docker, fournir un `SSE_INTERNAL_SECRET` aléatoire partagé entre le backend Slim et le daemon, et router `/brain/stream` vers le listener `SSE_LISTEN` sans le publier
- Les anciennes variables `SSE_QUEUE_TTL`, `SSE_POP_TIMEOUT` et `SSE_STREAM_TOKEN_TTL` sont remplacées par les nouveaux réglages documentés dans [`config/settings/sse.php`](config/settings/sse.php)
- Le preset `energy` étant devenu clair, vérifiez le rendu des agents qui l'utilisent, notamment l'exemple `coach`
- Aucune migration de base de données ; redéployer ensemble web, daemon SSE et workers, puis recharger les clients

## [2.1.0] - 2026-09-13

### Added
- **Authentification** : connexion persistante de l'interface normale et de la PWA pendant 7 jours maximum après connexion SSO, via un cookie `HttpOnly`, `Secure`, `SameSite=Lax` et une session Redis ; restauration par `POST /auth/remember` avec contrôle d'origine, sans prolonger la date limite ni stocker de jeton longue durée dans `localStorage`
- **Tests** : couverture de la restauration après fermeture, de l'expiration absolue, de la révocation des jetons dérivés, des protections inter-origines et de l'isolation du widget
- **Copie** : bouton transparent en superposition dans les blocs de code, de texte préformaté et les citations, sans espace réservé, avec confirmation accessible et copie du contenu actualisé dans le chat normal et le widget
- **Tests** : couverture de la coloration réactive pendant le streaming, des alias de langages, de l'échappement du code et de la copie des blocs et citations
- **PWA** : installation de l'interface normale en mode `standalone`, avec manifeste dynamique public `/manifest.webmanifest`, icônes PNG 192x192 et 512x512 et métadonnées d'installation iOS ; connexion Internet requise, sans service worker ni mode hors ligne
- **Configuration** : variable facultative `APP_NAME` (défaut : `Claire`) pour le titre de la page avant et après connexion et le nom de la PWA, sans renommer les agents, le widget ou le service OpenTelemetry
- **Tests** : couverture du manifeste, de l'échappement du nom dans le shell et des routes publiques et protégées avec le vrai routage Slim, à la racine et sous un chemin de montage
- **Documentation** : guide d'installation sur ordinateur, Android et iOS, configuration du nom et diagnostic du manifeste
- **Audio & Voix** : intégration de l'API audio Mistral pour la transcription (STT / whisper) et la synthèse vocale (TTS)
- **Audio & Voix** : routes compatibles OpenAI `POST /v1/audio/transcriptions` et `POST /v1/audio/speech` protégées par session Claire
- **Audio & Voix** : outil agent `generate_speech` permettant aux agents de générer des fichiers audio MP3 intégrés dans la conversation
- **Audio & Voix** : support de la dictée vocale dans l'interface web et le widget embarqué avec gestion de l'enregistrement et transcription
- **Audio & Voix** : synthèse vocale automatique ou à la demande dans le chat web et l'embed avec livraison du résultat en Base64 par SSE (`chat.audio.ready`) et lecteur audio intégré, sans streaming audio natif du fournisseur
- **Audio & Voix** : panneau de préférences audio (activation, synthèse auto, mode dictée, choix de la voix) dans l'interface web, le widget et la Mini-App Telegram
- **Audio & Voix** : nouvel endpoint `POST /config/audio` pour persister les préférences audio par utilisateur
- **Audio & Voix** : nouvel endpoint `POST /brain/audio` pour demander la synthèse vocale d'un message spécifique
- **Audio & Voix** : gestion du type de fichier `audio` (`File::FILE_TYPE_AUDIO`) et lecteur HTML dédié pour les fichiers audio générés (`.mp3`, `.ogg`, `.wav`, etc.)
- **Telegram** : prise en charge des messages vocaux et fichiers audio entrants avec transcription automatique et réponse vocale générée
- **Telegram** : envoi des fichiers audio générés par les agents sous forme de message audio/vocal Telegram
- **Telegram** : sélection de la voix préférée dans la Mini-App Telegram
- **Tests** : tests unitaires complets pour les services audio (`MistralAudioService`, `TelegramAudioService`, `AudioGeneratorService`, `ChatAudioPublisher`), les contrôleurs (`AudioController`, `ConfigController`), les jobs (`GenerateAudioJob`), le tool `TextToSpeechTool` et les composants frontend associés
- **Thèmes** : registre de thèmes d'agents et six presets versionnés (`cyberpunk`, `neon`, `energy`, `light`, `romantic`, `dark`), avec contrat de 71 tokens publics et variantes de contrôles et d'effets
- **Thèmes** : configuration YAML scalaire ou objet (`preset`, `tokens`, `variants`), appliquée à chaud dans l'interface normale et le Shadow DOM du widget
- **Authentification** : endpoint `POST /auth/resource-token` pour délivrer des jetons à durée courte, limités à un fichier, un flux conversation/session ou un lot de ressources
- **Telegram** : journal SQL `telegram_generation` avec suivi des tentatives et des livraisons de fichiers, et migration `Version20260912130000`
- **Maintenance** : commande `chat:maintenance` pour diagnostiquer les conversations, réconcilier les générations dont l'état orphelin est démontré et compacter les corps des journaux Telegram livrés, en simulation par défaut
- **Tests** : couverture renforcée de l'isolation des conversations, des retries et baux de queue, des jetons de ressources, des journaux Telegram, des thèmes et du rendu PDF

### Changed
- **Déconnexion** : remplacement de `GET /logout` par `POST /logout`, avec révocation de la session persistante et de ses jetons dérivés ; affichage d'une erreur si la révocation ne peut pas être confirmée
- **Coloration syntaxique** : remplacement de Highlight.js par Refractor comme tokenizer et rendu des tokens par Vue, avec cache des blocs inchangés et conservation des couleurs du thème ; les blocs sans langage ou avec un langage inconnu restent en texte brut
- **Messages** : attribution d'identifiants stables (`history-message-*`) aux messages d'historique dans `MessageFormatter`
- **Docker Compose** : ajout des variables de configuration pour l'audio Mistral (`MISTRAL_AUDIO_*`)
- **Rendu web** : shell HTML servi par `VueShell` et données HTTP/SSE structurées par `ChatDataRenderer` ; Vue assure le rendu des messages, du Markdown et des outils hors Telegram
- **Styles** : unification du socle CSS et de la coloration du code autour des tokens sémantiques, avec isolation des thèmes du widget vis-à-vis de la page hôte
- **Queue** : backend exclusivement Redis avec réservations, baux renouvelables, retries différés et conservation des jobs en échec ; protection contre le rejeu d'une génération ayant déjà tenté des outils
- **Workers** : recyclage par défaut après 256 jobs ou 3600 secondes, avec supervision dans l'image Docker
- **Telegram** : renouvellement des notifications de saisie pendant les traitements longs et conservation SQL des marqueurs anti-rejeu après compaction des journaux
- **PDF** : typographie, tableaux et pagination améliorés dans les documents générés
- **Dépendances** : mise à jour des paquets et limite mémoire PHPUnit portée à 256 Mo
- **Documentation** : exemples Docker et développement local complétés avec Redis, SSO et workers ; contrats API et procédures de migration et maintenance actualisés

### Fixed
- **PWA** : restauration automatique de la connexion à la réouverture lorsque le stockage de session a disparu ou que le jeton court a expiré, dans la limite des 7 jours de connexion persistante
- **Saisie** : recalcul de la hauteur du champ après chaque modification du contenu dans le chat normal et le widget, avec réduction après effacement ou envoi et agrandissement lors de la restauration du dernier échange annulé ; tests de régression dans les deux modes
- **Coloration syntaxique** : maintien des couleurs pendant les mises à jour SSE et sur les blocs Markdown encore ouverts, sans manipulation concurrente du DOM
- **PWA** : identité dérivée de `start_url` en omettant `id`, afin d'éviter une identité partagée entre plusieurs chemins de montage sur la même origine
- **Authentification** : comparaison des routes publiques relativement au chemin de montage, tout en conservant la protection de `/auth/refresh` et `/auth/resource-token`
- **Authentification** : correction de l'exception `No base path defined.` en récupérant le chemin depuis `base_url`, disponible avant `RouteRunner`, plutôt que depuis `RouteContext::getBasePath()`
- **Conversations** : restauration de la dernière conversation au rechargement et meilleure isolation des utilisateurs, conversations et opérations asynchrones
- **Chat** : fiabilisation des états de génération, du traitement des conflits, des retries et de l'affichage des outils interrompus
- **SSE** : réduction de la latence Redis, sécurisation des flux par portée et fermeture des connexions et timers lors du démontage du frontend
- **Audio** : corrélation des demandes et résultats pour éviter d'appliquer une synthèse à un message ou une conversation obsolète
- **Fichiers** : rendu des images protégées et partage des jetons de ressources entre fichiers et flux, sans propager les identifiants d'authentification aux URL tierces
- **PDF** : correction des valeurs par défaut de génération et de la gestion des appels d'outils interrompus
- **Interface** : ajustements des espacements et du comportement responsive du chat

### Removed
- **Thèmes (rupture)** : `BrainAvatar::CSS` remplacé par `THEME` ; champs YAML `css` / `css_inline` ignorés et retrait de `cssInline` / `dynamicCss` du contrat frontend
- **Authentification (rupture)** : abandon des anciens mini-tokens et des JWT de session dans les URL pour authentifier les fichiers et les flux ; utiliser les jetons de ressources dédiés
- **Fichiers (rupture)** : suppression de `/files/img_serve/{id}` au profit de `/files/serve/{id}`
- **Rendu web** : retrait de `ChatHtmlRenderer` et des fragments HTML serveur du pipeline de chat, remplacés par le rendu Vue

### Migration
- Déployer ensemble le backend et les bundles frontend pour la nouvelle déconnexion en POST ; une nouvelle connexion SSO active la persistance sur 7 jours, qui nécessite HTTPS et la conservation des sessions dans Redis
- Sauvegarder les données et suspendre les traitements avant d'appliquer `./console migrations:migrate`, puis vider le cache compilé et redémarrer les processus web et les workers
- Migrer les thèmes des agents externes et les clients API utilisant les anciens liens de fichiers ou mini-tokens ; reconstruire les bundles pour les installations depuis les sources
- Conserver les données Redis : le journal SQL Telegram ne remplace pas la queue Redis et la version finale ne comporte pas d'outbox SQL
- Voir les [consignes de mise à niveau](README.md#mise-à-niveau-vers-210) et la [maintenance des journaux](README.md#journaux-et-maintenance)

## [2.0.0] - 2026-08-20

### Added
- **Frontend** : application partagée Vue 3 et TypeScript, compilée avec Vite
- **Tests** : tests Vitest du bootstrap, de la session et du cycle de vie du widget
- **Docker** : étape de build Node dédiée pour compiler les bundles Vue dans l'image Docker
- **RAG** : nouvelle entité `RagDocument` et repository dédiés, avec migration créant la table `rag_document` pour gérer les documents indexés par utilisateur
- **RAG** : service `RagService` centralisant l'indexation, le découpage et la recherche, ainsi que les endpoints `/rag/*` (liste, upload, texte, URL, activation, suppression, segments)
- **RAG** : outil agent `rag_search` pour interroger les documents actifs de l'utilisateur
- **RAG** : variables `RAG_CHUNK_SIZE` et `RAG_TOP_K` pour régler le découpage des segments et le nombre de résultats
- **Telegram** : validation de l'identifiant Telegram (numérique uniquement) et détection d'un identifiant déjà associé à un autre compte

### Changed
- **Embed** : distribution sous forme de Custom Element (`<claire-chat-widget>`) avec Shadow DOM et bundle IIFE autonome
- **Session** : authentification et rafraîchissement JWT limités aux requêtes Claire, sans remplacement global de `window.fetch`
- **Rendu HTML** : pages et fragments produits avec Twig, messages SSE rendus côté PHP (`ChatHtmlRenderer`)
- **Qualité** : audit et nettoyage du code LLM, refonte des en-têtes CORS et amélioration des tests unitaires
- **RAG** : vector stores désormais isolés par utilisateur et reconstruits automatiquement après modification
- **Telegram** : refonte de l'interface de configuration (statut, alertes succès/erreur) avec possibilité de dissocier un compte
- **Docker** : optimisation du build et suivi de `composer.lock` pour des builds reproductibles
- **CI** : correction du workflow GitHub Actions de build Docker

### Removed
- **Frontend historique** : suppression de htmx et des scripts JavaScript globaux remplacés par Vue
- **Rendu historique** : suppression du moteur de templates, de son middleware, de ses extensions et de ses caches
- **RAG** : suppression de l'indexation RAG monolithique dans `FileController`, remplacée par `RagService`

## [1.6.0] - 2026-08-10

### Added
- **Mémoire long terme** : ajout d'une mémoire utilisateur optionnelle et évolutive, partagée entre les conversations
- **Mémoire long terme** : reconstruction de la mémoire depuis les résumés des conversations existantes
- **Configuration** : ajout des variables `LONG_TERM_MEMORY_MAX_CHARACTERS`, `LONG_TERM_MEMORY_UPDATE_EVERY_USER_MESSAGES` et `LONG_TERM_MEMORY_REBUILD_BATCH_SIZE`
- **UI** : activation et reconstruction de la mémoire long terme depuis l'interface web, le widget et la Mini-App Telegram
- **Base de données** : ajout de la table `long_term_memory`, avec prise en charge de SQLite, PostgreSQL et MySQL

### Changed
- **Résumé** : la génération des résumés fait désormais évoluer périodiquement la mémoire durable lorsque celle-ci est activée
- **Conversations** : chaque nouvelle conversation utilise un canal SSE distinct et démarre avec un contexte LLM vide après la génération du message d'accueil

### Fixed
- **Historique** : la suppression du dernier échange cible explicitement la bonne conversation et replace le message utilisateur dans le champ de saisie
- **Historique** : rafraîchissement immédiat de l'affichage après la suppression du dernier échange, y compris sans flux SSE actif

## [1.5.3] - 2026-07-19

### Added
- **Observabilité** : ajout d'otel-gui à l'exemple Docker Compose pour consulter localement les traces, métriques et logs OpenTelemetry

### Changed
- **Docker** : utilisation de l'image `ghcr.io/metafab/otel-gui:latest`

### Fixed
- **Migrations** : correction de la migration des fichiers pour assurer la compatibilité SQL avec SQLite et PostgreSQL

## [1.5.2] - 2026-06-11

### Added
- **Observabilité** : Ajout de journaux (logs) détaillés dans `GenerateImageTool` et `ComfyUIService` pour améliorer le débogage de la génération d'images

### Changed
- **Markdown** : Remplacement de l'extension de coloration syntaxique `Spatie\CommonMarkHighlighter` par `Tempest\Highlight\CommonMark\HighlightExtension`

### Fixed
- **Image** : Meilleure gestion des erreurs de workflow ComfyUI avec affichage des détails d'erreur spécifiques au lieu d'un message générique

## [1.5.1] - 2026-05-12

### Fixed
- **Observability** : Correction de la compatibilité avec `NeuronAI\Observability\ObserverInterface` — ajout du paramètre manquant `?string $branchId = null` dans les méthodes `onEvent()` de `App\Brain\Observability\Observer` et `App\Brain\Event\TimestampObserver`

## [1.5.0] - 2026-05-07

### Added
- **Session/Auth** : Nouveau service `JwtTokenService` pour centraliser la génération et la validation des JWT de session et mini-token
- **Session/Auth** : Nouvel endpoint `GET /auth/refresh` pour déclencher un rafraîchissement silencieux de session côté navigateur
- **Session/Auth** : Nouvel endpoint `POST /auth/embed/exchange` pour échanger un token SSO contre un token de session Claire (mode widget)
- **Session/Auth** : Nouvelles options de configuration `SESSION_REFRESH_BEFORE_EXPIRE` et `SESSION_REFRESH_MIN_INTERVAL`
- **UI** : Nouveau rendu partagé pour harmoniser les pages d'accueil, callback d'authentification et erreurs
- **Embed** : Nouveau mode widget avec endpoint `GET /embed`, bootstrap JS `window.claireEmbed(...)` et teardown `window.destroyClaireEmbed()`
- **Embed** : Nouvelle page de test `public/embed.html` pour valider l'intégration dans un site tiers
- **UI** : Nouveaux composants partagés pour le chat, les options, les modales et la barre embed

### Changed
- **Session/Auth** : Refonte du cycle de vie des tokens (stockage structuré en `sessionStorage`, refresh planifié, backoff, propagation via en-têtes)
- **Session/Auth** : Unification du paramètre de query des ressources protégées (`token` remplace l'ancien `minitoken` dans les URLs)
- **Middleware** : `AuthMiddleware` et `JwtSessionMiddleware` ignorent explicitement la route 404 nommée pour éviter les effets de bord sur la page non trouvée
- **Rendu HTML** : Les pages d'erreur et de callback SSO utilisent un layout partagé
- **UI** : Séparation du mode normal et du mode embed sans duplication
- **CSS** : Normalisation des sélecteurs et des variables CSS avec préfixe `claire-` pour limiter les collisions côté intégration
- **Styles** : Optimisations de `public/css/style.css` et ajustements de styles des brains (`public/css/einstein.css`, addons YAML)

### Removed
- **Session/Auth** : Suppression du service `MiniToken` (fusionné dans `JwtTokenService`)

## [1.4.7] - 2026-04-26

### Added
- **SSE** : Nouvelles options de configuration `SSE_QUEUE_TTL` (durée de vie des messages en file d'attente) et `SSE_POP_TIMEOUT` (timeout de lecture bloquante)
- **Files** : Fusion des entités `File` et `ChatHistoryFile` pour une gestion unifiée des fichiers générés et uploadés
- **Files** : Nouvelle colonne `kind` dans l'entité `File` pour différencier les types de fichiers (`generated_image`, `generated_pdf`, `upload`)

### Changed
- **SSE** : Optimisation du flux Server-Sent Events avec nettoyage automatique de la file d'attente Redis à l'ouverture du flux
- **SSE** : Amélioration de la gestion des connexions Redis dans `ChatStreamPublisher` et `ChatStreamSubscriber`
- **Image/PDF** : Optimisation de la génération et du stockage des fichiers (images et PDF)
- **Image/PDF** : Post-traitement amélioré des messages contenant des fichiers générés
- **Queue** : Amélioration du `QueueWorker` avec meilleure gestion des événements de terminaison
- **Redis** : Ajout de la méthode `clearList()` pour purger efficacement les files Redis
- **Rendu HTML** : Amélioration du traitement des fichiers générés pour les images et PDF

### Fixed
- **Telegram** : Correction de l'envoi des images dans les messages Telegram (gestion améliorée des fichiers générés)
- **Brain** : Correction du formatage des messages avec contenu OutOfContext (OC)
- **Brain** : Correction du traitement des nouveaux messages lorsque le contenu est à l'intérieur des appels d'outils
- **FileController** : Correction du endpoint `/files/img_serve/{id}` avec meilleure gestion des en-têtes de cache

## [1.4.6] - 2026-04-22

### Changed
- **SSE** : Refonte complète du flux Server-Sent Events utilisant une file d'attente Redis bloquante (`BRPOP`) pour une livraison plus fiable des messages (modèle wait/notify)
- **SSE** : Suppression du mécanisme de tampon (buffer) et des numéros de séquence (`seq`), la file d'attente Redis garantissant désormais l'ordre et la persistance temporaire
- **SSE** : Centralisation des réglages dans `config/settings/sse.php` (nouvelles variables `SSE_QUEUE_TTL` et `SSE_POP_TIMEOUT`)
- **SSE** : Nettoyage automatique de la file d'attente de session à l'ouverture du flux pour éviter les messages résiduels
- Fusion des entités `File` et `ChatHistoryFile` pour unifier la gestion des fichiers

### Added
- **Génération de PDF** : Nouveau outil `generate_pdf` pour créer des documents PDF depuis du HTML ou du Markdown
  - Service `PdfGeneratorService` basé sur mPDF avec support des marges, orientation et formats de page (A4, Letter, A3, A5)
  - Tool `PdfGeneratorTool` intégré aux agents IA avec post-processing automatique des messages
  - Processeur de fichiers générés pour l'affichage des images et PDF
  - Variables d'environnement : `PDF_ENABLED`, `PDF_DEFAULT_FORMAT`, `PDF_DEFAULT_PAGE_SIZE`, `PDF_TEMP_DIR`
  - Service `GeneratedFileService` pour la gestion centralisée des fichiers générés
- Tests unitaires pour `PdfGeneratorTool` et le processeur de fichiers générés

### Changed
- **Configuration** : Consolidation des settings d'outils dans `config/settings/tools.php` (searXNG, ComfyUI, PDF)
- **Queue** : Force flush des logs OpenTelemetry après chaque traitement de job worker
- **Docker** : Suppression des modules Caddy Mercure et Vulcain du Dockerfile
- Remplacement de l'ancien traitement d'images par un processeur prenant en charge images et PDF

### Removed
- Suppression du fichier de configuration `config/settings/comfyui.php` (fusionné dans `tools.php`)

## [1.4.6] - 2026-04-22

### Added
- Nouvelle entité `ChatHistoryFile` pour lier les fichiers générés aux conversations (suppression en cascade)
- Migration de base de données pour la table `chat_history_file`
- Architecture de jobs séparés : `StartThreadJob` et `NewMessageJob` pour web et Telegram
- Rendu dédié pour l'affichage des appels d'outils

### Changed
- Optimisation du filtrage des messages OutOfContext (OC) pour éviter les messages vides ou mal formatés
- **Queue**: Refonte de l'architecture queue/jobs avec séparation des responsabilités
- **Queue**: Déplacement des classes Queue de `src/Queue/` vers `src/Services/Queue/`
- **Queue**: Nouvelles options de configuration pour le worker via variables d'environnement (`QUEUE_WORKER_TIMEOUT`, `QUEUE_WORKER_MAX_JOBS`, `QUEUE_WORKER_MAX_TIME`)
- **Queue**: Les options du worker utilisent les valeurs par défaut de la configuration si non spécifiées en ligne de commande
- **SSE**: Réécriture complète de la gestion des Server-Sent Events pour les nouveaux messages et nouvelles conversations
- **Telegram**: Réécriture et amélioration du service Telegram
- Renommage de `TelegramWebAppValidator` en `TelegramValidator`
- Remplacement de `chatId` par `threadId` pour plus de cohérence
- Simplification du JavaScript (réduction de 1100+ lignes)
- Amélioration de `ChatHistory/UserChatHistory` et suppression de `SummaryChatHistory`
- Mise à jour de la bibliothèque `phptg/bot-api` et suppression du patch

### Fixed
- Correction de la logique de résumé (vérifie le résumé et non le titre)
- Correction de la génération des résumés de conversation

### Removed
- Suppression du patch `phptg-curl-close.patch`
- Suppression de `TelegramWebAppController` (fonctionnalité intégrée au contrôleur principal)
- Suppression de `WebChatMessageJob` (remplacé par les nouveaux jobs)
- Suppression de `SummaryChatHistory`, `JobContext` et `StreamState`
- Suppression de la gestion Redis interne dans le worker

## [1.4.5] - 2026-04-17

### Added
- Validation HMAC des données d'initialisation Telegram pour la Mini-App
- Variable d'environnement `BASE_URL` pour définir l'URL de base de l'application (utilisée pour les URLs absolues dans les emails, webhooks, etc.)

### Changed
- **BREAKING**: L'authentification SSO OpenID Connect est désormais obligatoire (suppression du fallback utilisateur de démonstration)
- **BREAKING**: Suppression du mode daemon Telegram (polling) - seul le mode webhook est supporté
- **BREAKING**: La commande `telegram:webhook` utilise maintenant `--set` (utilise `BASE_URL`) au lieu de `--domain` et `--url`
- Mise à jour de `OidcClient` avec gestion améliorée des tokens et revocation
- Optimisation du JavaScript avec chargement différé des ressources non critiques
- Nettoyage du code suite à l'analyse PHP Insights
- Amélioration du rendu Markdown dans les messages Telegram

### Fixed
- Corrections de formatage MarkdownV2 pour Telegram
- Correction de l'URL du webhook Telegram pour utiliser la `BASE_URL` configurée
- Corrections mineures de formatage MarkdownV2 pour Telegram

### Removed
- **BREAKING**: Suppression du support des fichiers `.env` - l'application utilise uniquement les variables d'environnement système/Docker (retrait de la dépendance `vlucas/phpdotenv`)

## [1.4.4] - 2026-04-15

### Added
- **Mini-App Telegram** : Interface web complète embarquée dans Telegram avec authentification automatique
  - Contrôleur `TelegramWebAppController` avec validation des données WebApp
  - Service `TelegramWebAppValidator` pour vérifier l'intégrité des données Telegram
  - Ressource HTML avec interface Telegram dédiée
  - Support de la configuration utilisateur (brain, workflow ComfyUI) dans la mini-app
  - Endpoint API sécurisé pour la mini-app (`/telegram/webapp/*`)
- Commande `telegram:set-menu-button` pour configurer le bouton du menu Telegram pointant vers la Mini-App
- Support complet des données d'initialisation Telegram (user, hash, auth_date) avec validation HMAC

### Changed
- Refonte du service `TelegramService` pour supporter la Mini-App avec méthodes d'envoi de messages et gestion des erreurs améliorées
- Mise à jour des routes Telegram pour inclure les endpoints de la Mini-App

### Fixed
- Correction dans `ComfyUIService` pour la gestion des workflows
- Correction de la détection des workflows dans `ComfyUIWorkflowRegistry`
- Amélioration de la gestion des erreurs Redis dans `RedisClient`

## [1.4.3] - 2026-04-13

### Changed
- Migration de tout le JavaScript inline vers un fichier dédié `public/js/app.js` pour une meilleure maintenabilité
- Ajustement du ratio d'aspect des images dans les workflows ComfyUI (flux.yaml, zit.yaml)

### Fixed
- Correction mineure dans `RedisClient`

## [1.4.2] - 2026-04-12

### Added
- Fonction `App::Env()` pour remplacer l'ancien helper `env()` avec une approche plus robuste
- Support de ZImage Turbo pour la génération d'images (workflow plus rapide et léger)

### Changed
- **Queue**: Migration de l'architecture Sorted Set (ZRANGEBYSCORE) vers List (BRPOP/LPUSH) pour une exécution immédiate des jobs
- **Queue**: Suppression du paramètre `availableAt` - tous les jobs sont exécutés dès que possible
- **Queue**: Remplacement du polling PHP par un blocage Redis avec `BRPOP` (timeout configurable)
- **Queue**: Option `--sleep` remplacée par `--timeout` dans `queue:work`
- **Queue**: Le worker n'attend plus en PHP quand la queue est vide, mais bloque directement dans Redis
- Sauvegarde des sessions Telegram uniquement si des modifications ont été détectées (optimisation SQLite)
- Nettoyage du code suite à l'analyse PHP Insights
- Suppression des configurations de serveurs web alternatifs non utilisés
- Mise à jour des tests unitaires

### Fixed
- Correction des migrations pour assurer la compatibilité avec PostgreSQL (renommage de la table `user` en `account`)
- Correction du rafraîchissement forcé de l'entité de session Telegram, particulièrement utile pour SQLite
- Correction des migrations pour éviter les conflits de noms de tables réservés

### Removed
- **RedisClient**: Suppression des méthodes inutilisées `eval()`, `zadd()`, `expire()`, `ping()`
- **ComfyUI**: Suppression du support SDXL et de la génération de mots-clés (remplacé par ZImage Turbo)

## [1.4.1] - 2026-04-11

### Added
- Support de la variable `{{USER}}` dans les instructions de tous les agents, remplacée par le nom d'affichage de l'utilisateur
- Documentation de l'authentification SSO OpenID Connect via `/auth/sso` et `/auth/callback`, avec fallback automatique sur un utilisateur de démonstration si OIDC n'est pas configuré
- Documentation de l'association d'un compte utilisateur web avec Telegram via l'enregistrement d'un identifiant Telegram dans l'interface
- Documentation des commandes Telegram `telegram:webhook` et `telegram:set-commands`, ainsi que du secret `TELEGRAM_WEBHOOK_SECRET`

### Changed
- Validation du brain actif lors de la connexion pour éviter de conserver une sélection invalide
- Initialisation des addons depuis `/opt/addons` lorsqu'ils ne sont pas encore présents
- Mise à jour du README pour refléter la version 1.4.1, l'endpoint `/files/img_serve/{id}`, les types de fichiers acceptés et la persistance des workflows ComfyUI côté web/Telegram

### Fixed
- Correction des retours à la ligne dans les messages
- Suppression du retour automatique en bas de conversation pendant le streaming
- Désactivation de l'affichage d'image pendant le streaming
- Alignement de la documentation sur le comportement actuel du streaming SSE par onglet via `sessionId`
- Nettoyage de code divers

## [1.4.0] - 2026-04-09

### Added
- Nouvelles méthodes dans `RedisClientInterface`: `ping()`, `close()`, `setReadTimeout()`, `reconnect()`
- Variable d'environnement `REDIS_READ_TIMEOUT` (défaut: 5.0s) pour configurer le timeout de lecture Redis
- Implementation complete de Server-Sent Events (SSE) pour le streaming des reponses
- Support des workers de queue multiples dans Docker avec variable `QUEUE_WORKERS`
- Possibilite de supprimer le dernier message d'une conversation
- Identifiant SSE unique pour chaque connexion streaming

### Changed

- **BREAKING**: Déplacement du répertoire applicatif de `/www` vers `/opt/www` dans l'image Docker
- **BREAKING**: L'interface web passe en mode streaming uniquement (suppression du mode chat classique)
- Remplacement de `chatid` par `session_id` dans les endpoints pour plus de coherence
- Le `QueueWorkCommand` utilise l'abstraction cache au lieu de Redis directement
- Amelioration de l'interface utilisateur et corrections visuelles diverses
- Optimisation du systeme de files d'attente avec meilleure gestion des workers
- Amélioration du prompt de résumé dans `ShortMemory` pour mieux préserver les directives et préférences utilisateur
- **Telegram**: La commande `/brain` sans arguments affiche maintenant la personnalité actuelle ET la liste des personnalités disponibles
- **Telegram**: Reformattage de l'affichage des workflows ComfyUI (suppression des titres markdown, texte simple)

### Removed
- **Telegram**: Suppression de la commande `/list` (fonctionnalité intégrée dans `/brain`)

### Fixed
- Correction de la suppression du dernier message dans l'historique
- Correction de l'ajout de fichiers dans les conversations
- Correction de l'interface Telegram et gestion des sessions
- Correction du blocage des workers de queue après période d'inactivité causé par la fermeture de la connexion Redis
- Ajout de la reconnexion automatique Redis dans le worker avec détection via `ping()` avant chaque tentative de job
- Configuration du `readTimeout` Redis pour éviter les blocages indéfinis sur les opérations réseau
- Correction du formatage MarkdownV2 pour les slugs de workflows et de brains dans Telegram (remplacement du gras par du code monospace pour éviter les erreurs de parsing avec les underscores)

## [1.3.3] - 2026-04-05

### Added
- Infrastructure de queue minimaliste avec worker CLI `queue:work` basee sur Redis
- Integration du traitement Telegram en asynchrone via la queue

### Changed
- Simplification du modele de queue: un job est retire de la queue des sa prise en charge par le worker
- `TelegramService` implemente maintenant directement le contrat `QueueDoer`
- Mise a jour du `README.md` pour documenter la queue Redis et le lancement du worker

### Removed
- Suppression de la gestion des retries, des echecs et des reservations temporaires dans l'infrastructure de queue
- Suppression du statut logique des jobs dans le code applicatif de la queue
- Suppression de l'implementation Doctrine de la queue et de la migration associee

## [1.3.2] - 2026-04-05

### Added
- Registre de workflows ComfyUI chargeant automatiquement les fichiers YAML, YML ou JSON depuis `addons/comfyui/`
- Nouvelle option dans le menu web pour choisir le workflow ComfyUI actif lorsque ComfyUI est active
- Nouvelle commande Telegram `/comfyui` pour afficher et changer le workflow ComfyUI courant
- Documentation des workflows ComfyUI multiples dans le `README.md`

### Changed
- Evolution de l'integration ComfyUI pour supporter plusieurs workflows selectionnables, sur le modele des agents YAML
- Memorisation du workflow ComfyUI choisi dans la session utilisateur et dans les options persistantes de l'utilisateur
- Adaptation automatique du type de prompt image selon le workflow ComfyUI selectionne
- Le workflow ComfyUI par defaut peut etre force via `COMFYUI_DEFAULT_WORKFLOW`, sinon le premier fichier charge est utilise
- Suppression du README local dans `addons/comfyui/` au profit de la documentation centrale

### Removed
- Suppression du support de configuration mono-workflow via les variables `COMFYUI_WORKFLOW` et `COMFYUI_PROMPT_STYLE`

### Fixed
- Desactivation complete des options de workflow ComfyUI lorsque ComfyUI est desactivee
- Gestion plus explicite de l'absence de workflows ComfyUI valides

## [1.3.1] - 2026-04-04

### Added
- Prise en charge des photos dans le message d'ouverture Telegram quand l'avatar retourne une reponse contenant des images
- Generation automatique du titre et du resume de conversation si absents (pour les sessions Telegram)

### Changed
- Amelioration visuelle des themes de chat et de la feuille de style principale
- Harmonisation des valeurs de session Telegram avec les parametres utilisateur et les valeurs par defaut de `session.defaultParams`

### Fixed
- Application du timeout de workflow aux updates Telegram pour eviter un traitement sans limite de temps
- Correction du rendu MarkdownV2 des listes ordonnees envoye par Telegram
- Suppression du fichier de theme `public/css/flashy.css` devenu obsolete

## [1.3.0] - 2026-04-03

### Added
- Middleware de memoire courte pour resumer automatiquement l'historique quand la fenetre de contexte devient trop grande
- Instrumentation OpenTelemetry simplifiee pour les spans et logs internes des agents
- Bouton d'annulation du dernier echange dans l'interface web
- Bouton flottant pour revenir rapidement en bas de conversation
- Colonnes `display_messages` et `display_messages_count` dans `chat_history` pour separer l'historique LLM de l'historique d'affichage
- Migration de base de donnees pour convertir les historiques existants vers le nouveau format
- Timeout configurable sur les appels LLM et le workflow d'agent
- Parametres `llm.shortMemory` et `llm.summary` pour piloter la memoire courte et la generation de resumes
- Sauvegarde du message d'ouverture dans l'historique affiche a l'utilisateur

### Changed
- Mise à jour de la documentation pour le runtime Docker basé sur FrankenPHP/Caddy
- Documentation des variables `ENABLE_LETSENCRYPT` et `ACME_EMAIL` pour activer HTTPS automatique via Let's Encrypt
- Migration du runtime Docker principal vers FrankenPHP avec Caddy et activation des modules `transform-encoder`, Mercure et Vulcain
- Suppression de Tracy au profit d'OpenTelemetry pour l'observabilite et le diagnostic
- Amelioration de la persistance des conversations avec separation entre messages internes LLM et messages affichables
- Optimisation de la generation des resumes et de la sequence des messages historiques
- Amelioration de l'interface de chat avec affichage immediat du message utilisateur, meilleur etat de chargement et navigation plus fluide dans les longues conversations
- Le mode de chat par defaut passe a `stream`
- La liste des cerveaux par defaut remplace `flashy` par `calliope`
- Mise a jour du README pour refleter la version courante 1.3.0, le runtime FrankenPHP/Caddy, la disparition de Tracy et les nouvelles capacites de l'historique de conversation

### Fixed
- Correction et nettoyage des historiques de conversation invalides ou incomplets
- Suppression de l'indicateur textuel `Envoi en cours...` au profit d'un comportement de chargement plus discret

## [1.2.3] - 2026-03-31

### Added
- Documentation de la version 1.2.3 dans le README et le changelog

### Changed
- Mise à jour du README pour refléter la version courante 1.2.3 dans les exemples et l'introduction

### Added
- Filtrage des blocs internes `[OC]...[/OC]` avant rendu
- Tests unitaires pour le filtrage des balises `[OC]`
- Option de configuration `OPENAPI_CONTEXT_WINDOW` pour ajuster la fenêtre de contexte LLM
- Injection automatique de la date et de l'heure courantes dans les instructions système des agents et du RAG

### Changed
- Le rendu des messages filtre désormais les balises `[OC]` avant conversion Markdown et n'affiche plus les messages vides après nettoyage
- Le service Telegram filtre aussi les balises `[OC]` avant l'envoi des messages et légendes
- Le message d'accueil généré par l'agent encapsule désormais son prompt interne dans des balises `[OC]`

### Fixed
- Empêche l'affichage côté web et Telegram des contenus internes marqués `[OC]`

## [1.2.0] - 2026-03-21

### Added
- Horodatage des messages avec affichage relatif (il y a X min) et tooltip date complète
- Formatage des dates dans le renderer de messages
- Observer `TimestampObserver` pour l'ajout automatique des timestamps
- Tests unitaires pour le système d'horodatage des messages
- Ajout de la date courante dans le prompt système pour une meilleure contextualisation
- Support des cerveaux personnalisés via fichiers YAML dans `addons/agents/`
- Classe `YamlBrain` pour charger dynamiquement les agents depuis des fichiers YAML
- Intégration automatique des brains YAML dans `BrainRegistry`
- Fichier exemple `addons/agents/flashy.yaml` (réplique en YAML du cerveau Flashy IoT)
- Fichier exemple `addons/agents/coach.yaml` (exemple de cerveau coach personnel)
- Dépendance `symfony/yaml` pour le parsing YAML
- Support Docker avec image complète (Apache, PHP-FPM, Supervisor, fcron)
- Dockerfile multi-stage pour optimiser la taille de l'image
- Configuration Apache intégrée avec mod_rewrite et proxy_fcgi
- Healthcheck Docker sur l'endpoint `/health`
- Volume `/data` pour la persistance des données
- Variable d'environnement `DATA_PATH` pour configurer le chemin des données persistantes
- Entrypoint Docker pour la configuration dynamique
- Support OpenTelemetry dans l'image Docker
- Génération d'images avec ComfyUI (outil `generate_image`)
- Service `ComfyUIService` pour l'intégration avec ComfyUI
- Traitement des images générées dans le renderer HTML
- Post-processing des messages avec `PostProcessChatNode` et `PostProcessStreamingNode`
- Endpoint `/files/generated/{filename}` pour servir les images générées
- Support de deux styles de prompts pour ComfyUI : SDXL (keywords) et Flux (natural language)

### Changed
- Suppression du fichier CSS `claire.css` (migration vers CSS inline ou YAML)
- Refactoring de `BrainRegistry` pour améliorer la gestion des cerveaux YAML
- Amélioration de la gestion des nodes et tools dans `AgentTrait`
- Extension du trait `Tools` pour une meilleure extensibilité
- Optimisation de `TelegramService` pour la gestion des sessions et images générées
- Amélioration de `ComfyUIService` pour le post-processing des images
- Amélioration du service Telegram avec support des images générées
- Refactoring des traits de l'Agent (ajout de `Nodes` et `Tools`)
- Extension de l'interface `MessagePostProcessorInterface` pour le traitement des messages

### Fixed
- Correction de la détection du style de prompt ComfyUI (SDXL vs Flux)
- Correction du traitement des messages générés avec images
- Amélioration de la gestion des erreurs dans le service Telegram
- Correction des permissions de fichiers dans l'image Docker

## [1.1.0] - 2026-03-16

### Added
- Sécurisation du webhook Telegram avec token secret (`TELEGRAM_WEBHOOK_SECRET`)
- Commande `telegram:webhook` avec options `--domain` (HTTPS forcé, chemin auto-généré) et `--url` (URL complète)
- Sessions JWT stateless pour l'authentification
- Support de Telegram Bot avec sessions dédiées (`TelegramSession`)
- Gestion des sessions depuis la requête HTTP via `SessionFromRequestTrait`
- Tests unitaires supplémentaires (Auth, Settings, FileController, etc.)
- Commande console `cache:init` pour initialiser le cache
- Nouvelle commande console `telegram:set-commands` pour configurer le menu des commandes du bot Telegram
- Outil de recherche web (`web_search`) via SearXNG
- Support du SDK Telegram `phptg/bot-api` (remplace `irazasyed/telegram-bot-sdk`)
- Commandes Telegram mises à jour: `/start`, `/help`, `/brain`
- Entité `TelegramSession` pour persister les sessions utilisateurs Telegram
- Repository `TelegramSessionRepository` pour la gestion des sessions Telegram

### Changed
- Nettoyage du code avec Rector et PHP Insights
- Refactoring complet de la gestion des sessions (passage à JWT stateless)
- Remplacement de la bibliothèque Telegram par `phptg/bot-api`
- Mise à jour des contrôleurs pour utiliser `SessionFromRequestTrait`
- Refactoring de `Agent` avec séparation des traits (AIProvider, Constructor, Middleware, UserChatHistory)
- Amélioration du `BrainRegistry` pour la gestion des avatars
- Simplification de la gestion des réponses JSON avec `JsonRenderer`

### Fixed
- Correction de bugs sur les bordures d'affichage
- Correction des appels d'outils (tool calls)
- Correction de la summarisation pour les LLM qui ajoutent du texte avant les données
- Correction du mode streaming
- Correction des fins de ligne (CRLF → LF)
- Correction des permissions de fichiers
- Correction du chat Telegram avec gestion appropriée des sessions
- Correction du brain par défaut lors de la sélection invalide

## [1.0.0] - 2026-03-15

### Added
- **Multi-brains** : Support de multiples agents IA (brains) avec sélection dynamique
- **Système de fichiers** : Upload, gestion et téléchargement de fichiers
  - Support des tokens pour récupération de fichiers (compatible ChatGPT)
  - Support des extensions de fichiers configurables
  - Indicateur de téléchargement visuel
- **RAG (Retrieval-Augmented Generation)** : Recherche et injection de contexte dans les conversations
- **Mode streaming** : Réponses en temps réel des agents
- **Résumés automatiques** : Génération de résumés des conversations
- **Authentification** :
  - Support SSO/OpenID Connect
  - Middleware d'authentification
  - Gestion des utilisateurs avec historique de chat lié
- **Base de données** :
  - Intégration Doctrine ORM
  - Entité `ChatHistory` pour persister les conversations
  - Entité `User` pour la gestion des utilisateurs
  - Support SQLite, MySQL et PostgreSQL
  - Système de migrations Doctrine
- **Agent Tools** : Outils extensibles pour les agents IA
- **Observabilité** :
  - Intégration OpenTelemetry complète
  - Export OTLP
  - Auto-instrumentation Slim, PSR-18, Doctrine, cURL, Guzzle
- **Interface** :
  - Rendu HTML avec support Markdown
  - Mise en forme du code avec coloration syntaxique
  - Support des diagrammes Mermaid
  - Affichage optimisé pour mobile
  - Middleware de détection proxy
- **Configuration** :
  - Support des fichiers `.env` via vlucas/phpdotenv
  - Fonctions helper `env()` et `env_required()`
  - Classe `Settings` pour la configuration centralisée
- **Code quality** :
  - Intégration Rector pour la modernisation PHP 8.4
  - PHP Insights pour l'analyse de qualité
  - Pré-commit hooks pour les fins de ligne et permissions
- **Console** : Commandes Symfony Console pour la gestion de la base de données
- **Health check** : Endpoint `/health` pour le monitoring

### Changed
- Refactoring complet de l'Agent avec pattern Brain/Avatar
- Factorisation du chat et du streaming
- Mise à jour de la bibliothèque Neuron AI

### Fixed
- Correction de la gestion des erreurs et envoi vers OpenTelemetry
- Correction des dépendances
- Divers correctifs pour l'affichage mobile

---

[Unreleased]: https://github.com/semhoun/claire-chatbot/compare/2.4.2...HEAD
[2.4.2]: https://github.com/semhoun/claire-chatbot/compare/2.4.1...2.4.2
[2.4.1]: https://github.com/semhoun/claire-chatbot/compare/2.4.0...2.4.1
[2.4.0]: https://github.com/semhoun/claire-chatbot/compare/2.3.1...2.4.0
[2.3.1]: https://github.com/semhoun/claire-chatbot/compare/2.3.0...2.3.1
[2.3.0]: https://github.com/semhoun/claire-chatbot/compare/2.2.4...2.3.0
[2.2.4]: https://github.com/semhoun/claire-chatbot/compare/2.2.3...2.2.4
[2.2.3]: https://github.com/semhoun/claire-chatbot/compare/2.2.2...2.2.3
[2.2.2]: https://github.com/semhoun/claire-chatbot/compare/2.2.1...2.2.2
[2.2.1]: https://github.com/semhoun/claire-chatbot/compare/2.2.0...2.2.1
[2.2.0]: https://github.com/semhoun/claire-chatbot/compare/2.1.2...2.2.0
[2.1.2]: https://github.com/semhoun/claire-chatbot/compare/2.1.1...2.1.2
[2.1.1]: https://github.com/semhoun/claire-chatbot/compare/2.1.0...2.1.1
[2.1.0]: https://github.com/semhoun/claire-chatbot/compare/2.0.0...2.1.0
[2.0.0]: https://github.com/semhoun/claire-chatbot/compare/1.6.0...2.0.0
[1.6.0]: https://github.com/semhoun/claire-chatbot/compare/1.5.3...1.6.0
[1.5.3]: https://github.com/semhoun/claire-chatbot/compare/1.5.2...1.5.3
[1.5.2]: https://github.com/semhoun/claire-chatbot/compare/1.5.1...1.5.2
[1.5.1]: https://github.com/semhoun/claire-chatbot/compare/1.5.0...1.5.1
[1.5.0]: https://github.com/semhoun/claire-chatbot/compare/1.4.8...1.5.0
[1.4.7]: https://github.com/semhoun/claire-chatbot/compare/1.4.6...1.4.7
[1.4.6]: https://github.com/semhoun/claire-chatbot/compare/1.4.5...1.4.6
[1.4.5]: https://github.com/semhoun/claire-chatbot/compare/1.4.4...1.4.5
[1.4.4]: https://github.com/semhoun/claire-chatbot/compare/1.4.3...1.4.4
[1.4.3]: https://github.com/semhoun/claire-chatbot/compare/1.4.2...1.4.3
[1.4.2]: https://github.com/semhoun/claire-chatbot/compare/1.4.1...1.4.2
[1.4.1]: https://github.com/semhoun/claire-chatbot/compare/1.4.0...1.4.1
[1.4.0]: https://github.com/semhoun/claire-chatbot/compare/1.3.3...1.4.0
[1.3.3]: https://github.com/semhoun/claire-chatbot/compare/1.3.2...1.3.3
[1.3.2]: https://github.com/semhoun/claire-chatbot/compare/1.3.1...1.3.2
[1.3.1]: https://github.com/semhoun/claire-chatbot/compare/1.3.0...1.3.1
[1.3.0]: https://github.com/semhoun/claire-chatbot/compare/1.2.3...1.3.0
[1.2.3]: https://github.com/semhoun/claire-chatbot/compare/1.2.0...1.2.3
[1.2.0]: https://github.com/semhoun/claire-chatbot/releases/tag/1.2.0
[1.1.0]: https://github.com/semhoun/claire-chatbot/compare/1.0.0...1.1.0
[1.0.0]: https://github.com/semhoun/claire-chatbot/releases/tag/1.0.0
