<h1 align="center"><code>&lt; CLAIRE /&gt;</code></h1>

<p align="center">
  <strong>Un assistant IA auto-hébergé, accessible sur le web, dans vos sites et sur Telegram.</strong>
</p>

<p align="center">
  <img src="claire-readme.png" alt="Portrait de Claire" />
</p>

![PHP](https://img.shields.io/badge/PHP-8.6%2B-777BB4?logo=php&logoColor=white) ![Vue](https://img.shields.io/badge/Vue-3-42B883?logo=vuedotjs&logoColor=white) ![Slim](https://img.shields.io/badge/Slim-4.x-4B4B4B) ![FrankenPHP](https://img.shields.io/badge/FrankenPHP-Caddy-ffb300) ![License](https://img.shields.io/badge/License-MIT-blue) [![Ask DeepWiki](https://deepwiki.com/badge.svg)](https://deepwiki.com/semhoun/claire-chatbot)

Claire réunit une interface de conversation, des agents personnalisables et des outils de recherche et de génération. Connectez votre fournisseur de modèles compatible OpenAI, configurez votre authentification OpenID Connect, puis utilisez la même application en plein écran, en widget embarqué ou avec un bot Telegram.

Le projet utilise PHP 8.6, Slim 4 et Neuron AI côté serveur, Vue 3 et TypeScript côté navigateur. L'image Docker regroupe FrankenPHP/Caddy, un daemon SSE et les workers de traitement. Une base SQL conserve les données applicatives ; Redis assure la queue et la coordination des traitements.

[Code source](https://github.com/semhoun/claire-chatbot) · [Image Docker](https://hub.docker.com/r/semhoun/claire-chatbot) · [Historique des versions](CHANGELOG.md)

## Sommaire

- [Fonctionnalités](#fonctionnalités)
- [Installation Docker](#installation-docker)
- [Configuration](#configuration)
- [Utilisation](#utilisation)
- [Cerveaux personnalisés (BrainRegistry)](#cerveaux-personnalisés-brainregistry)
- [Widget embarqué](#widget-embarqué)
- [Telegram](#telegram)
- [API et authentification](#api-et-authentification)
- [Architecture](#architecture)
- [Exploitation et mises à jour](#exploitation-et-mises-à-jour)
- [Développement](#développement)
- [Dépannage](#dépannage)

## Fonctionnalités

| Domaine | Ce que propose Claire |
| --- | --- |
| Conversations | Réponses en streaming SSE, arrêt coopératif, rendu Markdown et code, historique, reprise de conversation et suppression du dernier échange. |
| Assistants | Profils polyvalents ou documentaires, tous modifiables depuis l’administration. |
| Apparence | Six thèmes initiaux, thèmes partagés et clonables avec aperçu du chat et du widget. |
| Documents | Pièces jointes et recherche augmentée par documents personnels : fichiers, texte collé et URL. |
| Mémoire | Résumé automatique du contexte court, synthèse durable et rappel sémantique facultatifs entre les conversations. |
| Recherche web | Outil de recherche via une instance SearXNG. |
| Audio | Dictée, synthèse vocale, choix de voix et production de fichiers audio via Mistral. |
| Création | Génération d'images avec ComfyUI et de PDF depuis HTML ou Markdown. |
| Intégrations | Widget isolé en Shadow DOM, bot Telegram et Mini-App de configuration. |
| Installation mobile | Application web installable sur ordinateur et mobile, avec connexion Internet requise. |
| Exploitation | Traitements asynchrones Redis, journal de livraison Telegram, traces, métriques et logs OpenTelemetry. |

**À prévoir avant de démarrer :** un fournisseur LLM, un fournisseur OIDC, une base SQL et Redis. Les fonctions audio, recherche web, RAG, images et Telegram dépendent de services ou de réglages supplémentaires. L'auto-hébergement de Claire ne signifie pas que le modèle s'exécute localement : les échanges sont transmis au fournisseur configuré.

## Installation Docker

### 1. Préparer les services

Le chemin recommandé est le modèle de distribution [`docker/compose.yml`](docker/compose.yml). Il fournit Claire, Redis persistant et une interface OpenTelemetry, avec SQLite pour le stockage SQL.

Prérequis :

- Docker Engine et le plugin Docker Compose.
- Un domaine pointant vers le serveur ; les ports 80 et 443 doivent être accessibles pour le HTTPS automatique de l'exemple.
- Un endpoint LLM compatible OpenAI, un modèle et, si le fournisseur l'exige, une clé API.
- Un client OpenID Connect autorisant l'URI de retour `https://claire.example.com/auth/callback`, adaptée à votre domaine.
- Un secret JWT aléatoire d'au moins 32 caractères, conservé durablement.

```bash
git clone https://github.com/semhoun/claire-chatbot.git
cd claire-chatbot
openssl rand -hex 32
```

Enregistrez le secret généré dans votre gestionnaire de secrets ou dans l'environnement de déploiement sous `SESSION_JWT_SECRET`. Ne le régénérez pas à chaque lancement de Compose.

### 2. Adapter le modèle Compose

Modifiez [`docker/compose.yml`](docker/compose.yml) avant de démarrer :

| Réglage | Action |
| --- | --- |
| `BASE_URL`, `SERVER_NAME`, `ACME_EMAIL` | Remplacer le domaine et l'adresse de contact des certificats. |
| `OPENAPI_URL`, `OPENAPI_MODEL`, `OPENAPI_KEY` | Configurer votre fournisseur de modèles. Adapter aussi les modèles de résumé et d'embeddings. |
| `OPENID_WELLKNOWN_URL`, `OPENID_CLIENT_ID` | Configurer votre fournisseur OIDC et ajouter `OPENID_CLIENT_SECRET` si nécessaire. |
| `SESSION_JWT_SECRET` | Fournir la variable attendue par Compose. |
| `MISTRAL_AUDIO_ENABLED` | Mettre à `"false"` si vous ne configurez pas l'audio ; le modèle Compose l'active explicitement. |
| `ALLOWED_CORS_ORIGINS` | Ajouter les origines autorisées, notamment celles des sites utilisant le widget. |
| Port `4318` du service `otel-gui` | Restreindre son exposition au réseau d'administration, ou supprimer sa publication publique. |

Le fichier `compose.yml` **à la racine** est propre à un environnement de développement avec réseaux externes et reverse proxy. Ce n'est pas le modèle d'installation générique. Les commandes Docker de ce guide sélectionnent donc explicitement `docker/compose.yml`.

L'application lit les variables de ses processus, **pas un fichier `.env` PHP**. Compose peut utiliser un `.env` pour ses substitutions, mais seules les variables déclarées dans `environment` ou transmises explicitement arrivent dans le conteneur. Pour un emplacement sans ambiguïté, utilisez l'option Compose `--env-file /chemin/vers/claire.env` avec vos commandes.

### 3. Démarrer et initialiser

Depuis la racine du dépôt, avec la configuration et le secret disponibles :

```bash
docker compose -f docker/compose.yml config --quiet
docker compose -f docker/compose.yml pull
docker compose -f docker/compose.yml up -d

docker compose -f docker/compose.yml exec --user www-data claire \
  ./console migrations:migrate --no-interaction
docker compose -f docker/compose.yml exec --user www-data claire \
  ./console migrations:status

docker compose -f docker/compose.yml logs -f claire
```

**Le démarrage de l'image n'applique pas les migrations.** Cette séquence concerne une première installation : gardez le service hors trafic jusqu'à l'initialisation de la base. Pour un environnement existant, suivez la [procédure de mise à jour](#exploitation-et-mises-à-jour).

Ouvrez ensuite votre URL publique et connectez-vous avec le SSO. `GET /health` renvoie la version et la date ; ce contrôle ne remplace pas un essai de conversation pour vérifier le modèle, Redis et les workers.

### Données persistantes

| Volume du modèle | Chemin dans le service | Contenu |
| --- | --- | --- |
| `claire-data` | `/opt/data` dans Claire | Base SQLite, fichiers et données RAG. |
| `claire-redis` | `/data` dans Redis | Queue, états de génération et autres données Redis persistantes. |

Redis n'est pas un simple cache jetable. Conservez sa persistance AOF et la politique `maxmemory-policy noeviction` du modèle. Ne lancez pas `docker compose down -v` pour une mise à jour ordinaire : cette option supprime les volumes.

## Configuration

Les fichiers [`config/settings/`](config/settings/) constituent la référence détaillée. Les valeurs ci-dessous sont les défauts du code lorsqu'ils existent ; le modèle Compose peut les remplacer.

### Socle applicatif

| Variable | Usage / défaut |
| --- | --- |
| `BASE_URL` | URL publique obligatoire, en HTTPS pour la production. |
| `APP_NAME` | Nom de l'interface normale et de la PWA ; `Claire`. Ne renomme ni les agents ni le widget. |
| `OPENAPI_URL` | URL de base de l'API LLM, obligatoire. |
| `OPENAPI_MODEL` | Modèle de conversation, obligatoire. |
| `OPENAPI_KEY` | Clé du fournisseur, selon ses exigences. Le préfixe est bien `OPENAPI_`. |
| `OPENAPI_MODEL_MINI` | Modèle partagé par les résumés, la consolidation de la mémoire et le choix du ton. Reprend `OPENAPI_MODEL` si absent. |
| `OPENAPI_MODEL_EMBED` | Modèle d'embeddings nécessaire au RAG. |
| `OPENAPI_CONTEXT_WINDOW` | Fenêtre de contexte ; `50000`. |
| `OPENAPI_REQUEST_TIMEOUT` | Timeout HTTP du fournisseur en secondes ; `180`. |
| `OPENID_WELLKNOWN_URL` | URL de découverte OIDC, obligatoire. |
| `OPENID_CLIENT_ID` | Identifiant du client OIDC, obligatoire. |
| `OPENID_CLIENT_SECRET` | Secret du client, selon le fournisseur. |
| `OPENID_ACCESS_TOKEN_CLIENT_IDS` | Clients émetteurs autorisés pour l'échange de jetons d'accès SSO. Voir la [configuration OIDC](config/settings/oidc.php). |
| `OPENID_ADMIN_GROUP` | Identifiant exact du groupe administrateur des addons. Vide par défaut : aucun administrateur. |
| `OPENID_GROUPS_CLAIM` | Nom du claim dans l'ID token, `groups` par défaut. |
| `OPENID_GROUPS_SCOPE` | Scope supplémentaire si nécessaire pour obtenir ce claim. |
| `SESSION_JWT_SECRET` | Secret de signature stable, au moins 32 caractères. |
| Sessions HTTP | JWT et inactivité de 24 heures, limite absolue de sept jours dans `config/settings/session.php`. |
| `SESSION_REFRESH_BEFORE_EXPIRE` | Fenêtre de renouvellement avant expiration, en secondes ; `3600` par défaut, de `1` à `86400`. |
| `SESSION_REFRESH_MIN_INTERVAL` | Intervalle minimal entre tentatives de renouvellement ; `30`. |
| `ALLOWED_CORS_ORIGINS` | Origines séparées par des virgules sans espaces ; `*` par défaut. Préférer une liste explicite. |
| `DEBUG_MODE` | Mode debug ; `false`. Ne pas activer en production. |

### SQL et Redis

Définissez explicitement `DATABASE_KIND` : `sqlite`, `mysql` ou **`pgsql`** pour PostgreSQL. Le modèle Docker choisit SQLite ; le code ne fournit pas de pilote par défaut.

Pour MySQL/MariaDB ou PostgreSQL, ajoutez `DATABASE_HOST`, `DATABASE_PORT`, `DATABASE_NAME`, `DATABASE_USER` et `DATABASE_PASSWORD`. Avec SQLite, le fichier est `<DATA_PATH>/database.sqlite`.

| Variable | Usage / défaut |
| --- | --- |
| `DATA_PATH` | Répertoire des données ; `<dépôt>/var/data` hors image Docker. |
| `REDIS_HOST` | Hôte Redis, obligatoire et accessible aux processus web, SSE et workers. |
| `REDIS_PORT` | `6379`. |
| `REDIS_DATABASE` | `0`. |
| `REDIS_PASSWORD` | Mot de passe Redis, si configuré. |
| `REDIS_PREFIX` | Préfixe des clés ; `claire:`. |
| `REDIS_TIMEOUT` | Timeout de connexion en secondes ; `2.0`. |
| `REDIS_READ_TIMEOUT` | Timeout de lecture en secondes ; `20.0`. |
| `QUEUE_WORKERS` | Nombre de workers supervisés dans l'image ; `8`. |
| `QUEUE_WORKER_TIMEOUT` | Attente d'un job en secondes ; `5`. |
| `QUEUE_WORKER_MAX_JOBS` | Recyclage après `256` jobs ; `0` pour illimité. |
| `QUEUE_WORKER_MAX_TIME` | Recyclage après `3600` secondes ; `0` pour illimité. |
| `REDIS_GENERATION_SECONDS` | États `done`, `stopped` et erreurs résolues ; `172800` (2 jours). |
| `REDIS_DELETED_SECONDS` | Marqueur `deleted` après confirmation de la suppression ; `604800` (7 jours minimum). |
| `QUEUE_ACTIVE_RETENTION_SECONDS` | Délai depuis la mise en file avant passage en échec, hors bail valide ; `172800` (2 jours). |
| `QUEUE_DEAD_RETENTION_SECONDS` | Conservation des jobs `dead` après résolution ; `604800` (7 jours). |
| `QUEUE_CHAT_SUBMISSION_SECONDS` | Déduplication des soumissions du chat après succès ou échec définitif ; `172800` (2 jours). |
| `QUEUE_DEDUPLICATION_SECONDS` | Déduplication des mises à jour Telegram après succès ou échec définitif ; `604800` (7 jours). |

### Services optionnels

| Fonction | Variables principales |
| --- | --- |
| Recherche web | `SEARXNG_URL`. |
| RAG | `OPENAPI_MODEL_EMBED`, `RAG_CHUNK_SIZE=1000`, `RAG_TOP_K=4`. |
| Mémoire durable | `LONG_TERM_MEMORY_MAX_CHARACTERS=4000`, `LONG_TERM_MEMORY_UPDATE_EVERY_USER_MESSAGES=5`, `LONG_TERM_MEMORY_REBUILD_BATCH_SIZE=20`. |
| Arrêt coopératif | `CLAIRE_STOP_ENABLED=true` par défaut. Les migrations SQL doivent être appliquées ; utiliser `false` pendant la bascule des processus. |
| Mémoire sémantique | `SEMANTIC_MEMORY_ENABLED=false`, `OPENAPI_MODEL_EMBED` (fournisseur/modèle RAG partagé), `SEMANTIC_MEMORY_DIMENSIONS` (absent ou `0` : détection automatique ; entier positif : validation stricte). |
| Images | `COMFYUI_ENABLED=false`, `COMFYUI_URL`, `COMFYUI_DEFAULT_WORKFLOW`. |
| PDF | `PDF_ENABLED=true`, `PDF_DEFAULT_FORMAT=html`, `PDF_DEFAULT_PAGE_SIZE=A4`, `PDF_MAX_PAGES=100`, `PDF_TEMP_DIR`. |
| Telegram | `TELEGRAM_BOT_TOKEN`, `TELEGRAM_WEBHOOK_SECRET`, `TELEGRAM_BOT_USERNAME` pour `/stop@nomdubot`. |
| Observabilité | `OTEL_SERVICE_NAME`, exporteurs `OTEL_TRACES_EXPORTER`, `OTEL_METRICS_EXPORTER`, `OTEL_LOGS_EXPORTER` et endpoint `OTEL_EXPORTER_OTLP_ENDPOINT`. |

### Conversion PDF pour le RAG

Par défaut, Poppler extrait localement le texte des PDF, sans reconnaissance des scans. L’image Docker inclut `poppler-utils` ; hors Docker, installer ce paquet pour disposer de `pdfinfo` et `pdftotext`. Même avec Mistral, Claire vérifie le nombre de pages localement avant envoi.

Activer l’OCR transmet **le PDF complet** au fournisseur pour obtenir du Markdown, avec facturation par page. Seuls les imports PDF destinés au RAG déclenchent cette conversion. En cas d’erreur, Claire refuse l’import sans changer de fournisseur.

| Variable | Valeur par défaut ou rôle |
|---|---|
| `MISTRAL_OCR_ENABLED` | `false`. Mettre à `true` pour activer l’OCR distant. |
| `MISTRAL_OCR_API_KEY` | Clé dédiée requise si activé. |
| `MISTRAL_OCR_API_URL` | `https://api.mistral.ai/v1` (sans `/ocr`). |
| `MISTRAL_OCR_MODEL` | `mistral-ocr-4-1`. |
| `MISTRAL_OCR_TIMEOUT` | `120` secondes. |
| `PDF_MAX_PAGES` | `200` pages par import RAG. |
| `PDF_MAX_SIZE_MB` | `20` Mio par import RAG, sous réserve des limites HTTP et PHP. |

### Audio Mistral

L'audio est indépendant du fournisseur utilisé pour le chat. Configurez une clé Mistral dédiée et des voix acceptées par le fournisseur.

| Variable | Défaut du code / rôle |
| --- | --- |
| `MISTRAL_AUDIO_ENABLED` | `false`. |
| `MISTRAL_AUDIO_API_URL` | `https://api.mistral.ai/v1`. |
| `MISTRAL_AUDIO_API_KEY` | Clé de l'API audio. |
| `MISTRAL_AUDIO_TRANSCRIPTION_MODEL` | `voxtral-mini-latest`. |
| `MISTRAL_AUDIO_SPEECH_MODEL` | `voxtral-mini-tts-3-0`. |
| `MISTRAL_AUDIO_CHAT_EMOTION_ENABLED` | `false`. Active le choix automatique du ton pour les nouvelles synthèses du chat sur les voix Voxtral 3 prises en charge. |
| `MISTRAL_AUDIO_VOICES` | Tableau JSON de voix `{ "id": "...", "label": "..." }` ; `[]`. |
| `MISTRAL_AUDIO_DEFAULT_VOICE` | Identifiant par défaut ; première voix configurée si absent. |
| `MISTRAL_AUDIO_MAX_RECORDING_SECONDS` | Durée maximale de dictée web ; `300`. |

Les modèles réellement utilisés sont imposés côté serveur, même pour les routes audio acceptant un champ `model`. Le streaming natif du fournisseur audio n'est pas activé.

Le catalogue Compose propose Marie (`voice_592`, par défaut), Manon (`voice_3137`), Lea (`voice_589`) et Camille (`voice_3141`). Basculez le modèle, le catalogue et le défaut ensemble sur HTTP et les workers. Les anciennes préférences Marie sont résolues à la lecture, mais les clients de l'API TTS et de `generate_speech` doivent envoyer un identifiant présent au catalogue.

N'activez le ton automatique qu'après une recette d'écoute et de latence en préproduction. Le classifieur a au plus deux secondes, connexion comprise ; en cas d'échec, la lecture continue sans balise. Remettez le drapeau à `false` pour désactiver le ton automatique sans couper la synthèse.

## Utilisation

### Conversations et mémoire

Après connexion, choisissez un agent, démarrez une conversation et envoyez votre message avec ou sans pièces jointes. L'historique permet de retrouver les échanges ; la dernière conversation est restaurée après rechargement. Les générations sont isolées par utilisateur et conversation.

Les tours de conversation sont journalisés en SQL. En cas d'échec, un checkpoint permet de restaurer l'historique antérieur sans relancer automatiquement le modèle ni les outils. Après confirmation de cette restauration, le web et le widget retirent le tour échoué et récupèrent son texte et ses pièces jointes sans écraser une nouvelle saisie. Ce brouillon reste en mémoire dans l'interface, pas après un rechargement. **Les effets externes des outils et les fichiers déjà produits ne sont pas annulés** : une nouvelle soumission manuelle peut répéter ces actions.

Claire résume automatiquement le contexte court. La **mémoire long terme**, désactivée par défaut, s'active dans les préférences web, du widget ou de la Mini-App. Elle conserve une synthèse par utilisateur entre ses conversations, évolue périodiquement et peut être reconstruite depuis les résumés existants. Elle est supprimée avec le compte.

Lorsque l'arrêt coopératif est activé sur le serveur, le bouton **Arrêter** du chat normal/widget et la commande Telegram `/stop` ciblent la génération courante, même encore en queue. L'interface attend le terminal confirmé avant de permettre un nouvel envoi. Le message utilisateur et le texte partiel engagé sont conservés ; aucun audio automatique ni extrait de mémoire sémantique n'est produit pour ce tour. Un outil synchrone déjà lancé peut terminer : ses effets ne sont pas annulés. Une lecture réseau bloquante peut retarder l'arrêt. Fermer le widget ou perdre la connexion SSE ne demande pas l'arrêt. Les accueils ne sont pas concernés et la Mini-App n'a pas de bouton d'arrêt.

Cette conservation dépend de la confirmation durable de l'état `stopped`. Une panne avant cette confirmation peut entraîner la restauration du checkpoint antérieur, plutôt que la conservation du texte partiel.

La **mémoire sémantique** est une option séparée du profil textuel. Après activation serveur, chaque utilisateur choisit explicitement de l'activer dans les options web/widget ou la Mini-App. Seuls les nouveaux échanges éligibles, terminés avec succès sous ce consentement, envoient des extraits au fournisseur d'embeddings configuré. Aucun historique ancien n'est réindexé automatiquement. Le rappel partage les sources entre agents du même utilisateur, exclut la conversation courante et traite leur contenu comme des données non fiables. Une panne d'embeddings ne doit pas faire échouer le chat.

En mode automatique, Claire mesure les vecteurs reçus lors de l’indexation, sans requête de test. Le rappel réutilise les index compatibles existants. Si plusieurs dimensions sont admissibles pour le même fournisseur et modèle, Claire utilise la dernière taille observée en cache Redis (24 h). En cas d’ambiguïté sans cache, le rappel est ignoré jusqu’à la prochaine indexation ou au choix d’une dimension explicite.

Lors du rappel, le texte de la requête courante est également envoyé au fournisseur d'embeddings lorsqu'un index admissible existe. Tenez compte de ces transmissions et de leur coût avant d'activer cette fonction.

Désactiver cette option suspend le rappel et les nouvelles écritures sans effacer les extraits déjà indexés. Le bouton d'effacement dédié invalide les sources immédiatement en SQL ; la purge physique est reprise par les workers. Supprimer une source retire son éligibilité au rappel. Les index sémantiques résident dans `DATA_PATH/semantic-memory` (`var/data/semantic-memory` par défaut), séparément des documents RAG. Un changement de modèle ou de dimension n'entraîne pas de réindexation payante implicite. Le bouton de reconstruction du profil textuel reste indépendant.

Les workers reprennent les extraits en attente par lots bornés et exécutent aussi les purges lorsque la mémoire est désactivée. La recherche des comptes supprimés parcourt encore le registre des consentements : surveillez son coût sur les grandes installations. Les index vectoriels locaux ne remplacent pas un service de recherche distribué.

### Documents et recherche

Le panneau RAG permet d'ajouter un fichier, du texte ou une URL, de consulter les segments et d'activer, désactiver ou supprimer un document. Avec un modèle d'embeddings configuré et au moins un document actif, l'agent dispose de l'outil `rag_search`.

Les documents sont rattachés à l'utilisateur et stockés sous `<DATA_PATH>/rag`. Leur indexation fait appel au fournisseur d'embeddings configuré : tenez-en compte avant d'importer des données confidentielles.

La recherche web utilise séparément `SEARXNG_URL`. Elle ne remplace pas l'index documentaire personnel.

### Voix, images et PDF

- **Voix** : dictez un message, choisissez une voix et activez la lecture automatique ou demandez la synthèse d'une réponse. La lecture dépend aussi des règles d'autoplay du navigateur.
- **Fichiers audio** : l'outil `generate_speech` produit un MP3 conservé dans la conversation avec un lecteur protégé.
- **Images** : activez ComfyUI et renseignez le libellé et le graphe complet au format API dans l'administration. Placez `{{PROMPT}}` dans une entrée texte et éventuellement `{{SEED}}` sans guillemets dans une entrée numérique. La sauvegarde ne lance pas le graphe. Sans choix explicite, Claire utilise `COMFYUI_DEFAULT_WORKFLOW` s'il est actif, sinon le premier slug actif.
- **PDF** : l'outil `generate_pdf` accepte HTML ou Markdown, plusieurs formats de page, orientations et marges. Les documents sont liés à la conversation ; `PDF_TEMP_DIR` doit être accessible en écriture aux workers.

Pour les PDF personnalisés, privilégiez le HTML avec styles intégrés ou inline : couleurs, couvertures, encadrés, tableaux et typographie. Le moteur est **mPDF, pas un navigateur** : utilisez des blocs simples et du CSS d'impression plutôt que flexbox, grid ou JavaScript. Les marges nulles sont acceptées, mais chaque page doit conserver une surface imprimable positive.

Le rendu accepte uniquement les images raster résolues par les marqueurs Claire `@@GENERATED@@…@@`. Les ressources distantes, chemins locaux arbitraires, SVG, images `data:`, feuilles CSS externes, `@import` et CSS `url(...)` sont refusés ; les hyperliens ordinaires restent autorisés. Le contenu doit être en UTF-8 et ne pas dépasser 10 Mio. `PDF_MAX_PAGES` impose une limite positive de pages pendant le rendu, sans conserver de PDF partiel en cas de dépassement. Ces garde-fous ne constituent pas un plafond général de mémoire ou de temps CPU.

### Installer l'application web

Ouvrez directement Claire en HTTPS, hors navigation privée, puis utilisez l'installation proposée par votre navigateur :

| Plateforme | Parcours habituel |
| --- | --- |
| Chrome / Edge sur ordinateur | Icône d'installation dans la barre d'adresse ou menu du navigateur. |
| Chrome sur Android | Menu, puis « Installer l'application » ou « Ajouter à l'écran d'accueil ». |
| Safari sur iPhone / iPad | Partager, puis « Sur l'écran d'accueil » ; activer « Ouvrir comme app web » si proposé. |

La PWA concerne l'interface normale, pas le widget. Elle reste soumise au SSO et nécessite Internet : **aucun service worker ni mode hors ligne n'est fourni**. `APP_NAME` définit son nom et le titre de la page. Les navigateurs peuvent conserver temporairement l'ancien nom après un changement.

Le manifeste public est disponible à `/manifest.webmanifest`, ou sous le chemin de montage de Claire. Il doit renvoyer du JSON avec ses icônes accessibles, sans redirection SSO.

## Cerveaux personnalisés (BrainRegistry)

Tous les profils, y compris Claire et Einstein, sont stockés en base et modifiables depuis le site principal. Les profils et les workflows ComfyUI sont communs à l’instance. Les préférences `/config` restent personnelles.

| Mode | Comportement |
|---|---|
| Assistant polyvalent (`agent`) | Choisit ses outils selon la demande, y compris la recherche documentaire lorsqu’elle est disponible. |
| Assistant documentaire (`rag`) | Recherche automatiquement les passages pertinents dans les documents actifs de l’utilisateur avant de répondre. |

Les profils existants restent polyvalents. Changer de mode conserve le slug et l’historique. `DEFAULT_BRAIN` désigne le slug proposé aux nouveaux utilisateurs (`claire` par défaut). Pour retirer ce profil, choisissez d’abord un autre slug actif comme valeur par défaut.

### Autoriser les administrateurs

Configurez le fournisseur pour inclure dans chaque nouvel **ID token** du site une liste JSON de chaînes, par exemple `"groups": ["/claire/admins"]` pour `OPENID_ADMIN_GROUP=/claire/admins`. La casse et le chemin complet comptent. Un claim absent ou invalide laisse l'accès au chat, sans administration. Les clients autorisés du widget et les jetons d'accès ne donnent aucun droit.

Le droit expire au plus tard 15 minutes après l'émission du jeton et jamais après son expiration. Ni le renouvellement de session ni « se souvenir de moi » ne le prolongent. Repassez par le SSO et vérifiez votre brouillon avant de le soumettre manuellement. Un retrait du groupe est pris en compte à la prochaine preuve ; en cas de panne du fournisseur, aucun nouveau droit n'est accordé.

### Créer, cloner et retirer un addon

Choisissez un slug immuable et unique dans sa famille (lettre minuscule initiale puis lettres minuscules, chiffres ou `-`, 64 caractères au total ; `_` également admis pour les assistants et workflows). Pour un agent, indiquez le nom et l'instruction, puis éventuellement la description, l'avatar, les accueils et le thème. Réservez ce droit à des personnes de confiance : instructions et graphes affectent tous les utilisateurs.

La bibliothèque d’avatars est partagée entre administrateurs. Importez un fichier PNG, JPEG ou WebP (1 Mio et 16 mégapixels maximum). L’import est immédiat, même si vous annulez ensuite l’édition. L’enregistrement de l’agent applique le choix. Un portrait est public sur `BASE_URL/avatars/{id}` tant qu’au moins un agent actif l’utilise. Pour le supprimer, détachez-le de tous les agents, même inactifs.

Depuis la liste, **Cloner** ouvre une création inactive à partir de la version enregistrée, même si l’original est inactif. Adaptez le slug proposé (`neon-copie`, puis `neon-copie-2` si nécessaire). Annuler n’écrit rien. Enregistrer crée un identifiant distinct en version 1, sans historique, préférences ni tâches. Un assistant de tout type conserve la référence au même thème ; un workflow ComfyUI reprend son libellé et son contenu. Cloner un thème ne réaffecte aucun assistant.

Désactivez un addon pour le retirer des choix. Les conversations et fichiers restent lisibles. Un choix devenu indisponible doit être remplacé explicitement. Les demandes en attente ne sont pas redirigées, même si le slug est recréé ; une exécution déjà commencée peut finir. La suppression exige la saisie du slug et refuse les références dans `account.params`, `telegram_session.session_data` ou les défauts configurés. En cas de conflit (`409`), corrigez ces références ou rechargez la version actuelle avant de réessayer.

### Choisir un thème

Dans le formulaire de l’assistant, choisissez un thème actif ou laissez le choix par défaut (`cyberpunk`). Dans sa définition, écrivez par exemple `"theme": "energy"` ou omettez la clé. Un objet, même `{"preset":"energy"}`, est refusé (`422`). Si vous reprenez un ancien brouillon personnalisé, confirmez le choix du thème avant d’enregistrer.

| Thème initial | Ambiance |
| --- | --- |
| `cyberpunk` | Violet et rose, fond dégradé ; défaut de Claire. |
| `neon` | Cyan et bleu ; thème d'Einstein. |
| `energy` | Clair, orange sur fond crème. |
| `light` | Clair, éditorial, fond uni. |
| `romantic` | Rouge et bordeaux, finition satinée. |
| `dark` | Presque noir, accents bleus, fond uni. |

**Modifier un thème change le rendu de tous ses assistants au prochain chargement** du chat ou du widget, sans diffusion aux sessions ouvertes ni changement dans Telegram. Consultez la liste des usages avant d’enregistrer : elle distingue les affectations explicites du choix par défaut et inclut les assistants inactifs.

Pour personnaliser un seul assistant :

1. Dans **Thèmes**, cliquez sur **Cloner** dans la liste avant toute modification, ou créez un thème à partir des valeurs de `cyberpunk`. Le nouveau thème est indépendant, sans héritage.
2. Modifiez la copie et comparez les aperçus **Chat** et **Widget**. Activez le thème et enregistrez-le. **Enregistrer** dans l’éditeur d’un thème existant modifie celui-ci, sans créer de copie.
3. Sélectionnez le nouveau slug dans l’assistant concerné et enregistrez l’assistant. Les autres continuent de suivre l’original.

Réaffectez tous les assistants avant de désactiver ou supprimer leur thème. La suppression exige la saisie du slug. `cyberpunk` reste modifiable mais ne peut être ni désactivé ni supprimé.

### Modifier et prévisualiser un thème

En mode **Formulaire**, sélectionnez une zone de la miniature par clic, toucher, Entrée ou Espace pour ouvrir ses réglages. Les échanges sont fictifs, sans session, envoi ni appel IA. Testez aussi le widget ouvert (400 × 600) ou réduit. Les changements restent dans la miniature. **Réinitialiser** retire la variable : la valeur affichée vient de [`foundations.css`](frontend/styles/foundations.css), sans être ajoutée à la définition.

Réglez la couleur, son opacité ou sa valeur CSS. Pour les fonds compatibles, passez de **Couleur unie** à **Dégradé** et ajustez l’angle en degrés. Ajoutez un point sur la barre, déplacez-le à la souris, au doigt ou au clavier, puis ajustez sa position (0 à 100 %) et sa couleur. Conservez au moins deux points. Seul le mode choisi est enregistré. Utilisez la saisie CSS pour les expressions complexes, ombres, polices et dégradés radiaux ou coniques.

L’onglet **JSON** édite le même brouillon, sans slug, état ni version. Exemple de définition de thème (pas d’assistant) :

```json
{
  "tokens": {"--claire-accent": "#005c9f", "--claire-bubble-radius": "14px"},
  "variants": {"controls": "solid", "effects": "none"}
}
```

Les objets `tokens` et `variants` sont requis, éventuellement vides (`{}`). En JSON, la sélection des zones est désactivée. Si la saisie est invalide, le dernier aperçu valide reste visible. Corrigez la saisie ou restaurez explicitement la dernière définition valide pour revenir au formulaire ou enregistrer.

Après redirection SSO, le même administrateur peut retrouver une seule fois son brouillon dans le même onglet sous 30 minutes (`sessionStorage`), y compris le JSON incomplet. Vérifiez-le avant de le soumettre. En cas de conflit de version (`409`), copiez vos changements avant de confirmer le rechargement. Aucun écrasement ni clonage automatique.

### Résolution et sécurité des thèmes

`ThemeRegistry` lit les thèmes actifs en base à chaque opération, sans cache persistant ni fusion. Une référence absente ou invalide conduit à `cyberpunk`, puis aux styles communs si nécessaire. Les YAML ne sont plus relus au démarrage.

Fournissez uniquement des valeurs de propriété CSS (chaînes non vides, 1 024 caractères maximum). Les clés sont sensibles à la casse. Les déclarations, sélecteurs, chargements externes, commentaires et échappements sont refusés. L’API administrateur liste ou crée les thèmes sur `GET` ou `POST /admin/themes` ; `PUT` et `DELETE /admin/themes/{id}` exigent la version courante. Une définition invalide produit une erreur par champ (`422`), un doublon ou conflit d’usage ou de version un `409`.

Le bootstrap expose toujours un objet de la forme suivante dans `brainInfo` et `brains`, y compris lorsque les maps sont vides :

```json
{"preset":"cyberpunk","tokens":{},"variants":{}}
```

Vue applique les tokens et les attributs `data-theme-controls` / `data-theme-effects` à `.claire-app`. Le changement d'agent retire les anciennes surcharges. Le widget applique le même thème dans son Shadow DOM, sans modifier la page hôte ni télécharger de feuille CSS d'agent.

**Migration des anciens agents :** `BrainAvatar::CSS` est remplacé par `THEME`. Les champs YAML `css` et `css_inline` sont ignorés ; `cssInline` et `dynamicCss` ne font plus partie du contrat frontend.

### API interne des thèmes

La source officielle est [`config/themes/contract.json`](config/themes/contract.json), un fichier interne au dépôt, pas un endpoint HTTP. Voici les **71 tokens publics**, regroupés par rôle. Les valeurs de référence restent dans les presets et [`frontend/styles/`](frontend/styles/).

- **Typographie et schéma de couleurs (4)** : `--claire-font`, `--claire-font-heading`, `--claire-font-mono`, `--claire-color-scheme`.
- **Fonds et surfaces (8)** : `--claire-body-background`, `--claire-surface-chat`, `--claire-header-bg`, `--claire-input-bar-bg`, `--claire-surface-muted`, `--claire-surface-hover`, `--claire-surface-active`, `--claire-surface-code`.
- **Texte et accents (4)** : `--claire-text-primary`, `--claire-text-secondary`, `--claire-accent`, `--claire-accent-light`.
- **Bordures et focus (4)** : `--claire-border`, `--claire-border-strong`, `--claire-focus-ring`, `--claire-placeholder`.
- **Rayons (5)** : `--claire-radius`, `--claire-radius-sm`, `--claire-radius-md`, `--claire-radius-lg`, `--claire-bubble-radius`.
- **Bulles et métadonnées (8)** : `--claire-bubble-sent-background`, `--claire-bubble-sent-text`, `--claire-bubble-sent-meta`, `--claire-bubble-received-background`, `--claire-bubble-received-text`, `--claire-bubble-received-meta`, `--claire-bubble-border`, `--claire-bubble-shadow`.
- **Contrôles (8)** : `--claire-control-background`, `--claire-control-text`, `--claire-control-hover`, `--claire-control-primary-background`, `--claire-control-primary-text`, `--claire-control-send-background`, `--claire-control-send-text`, `--claire-control-shadow`.
- **Champs (4)** : `--claire-field-background`, `--claire-field-focus-background`, `--claire-field-border`, `--claire-field-focus-shadow`.
- **Panneaux, dialogues et infobulles (4)** : `--claire-panel-background`, `--claire-dialog-background`, `--claire-dialog-shadow`, `--claire-tooltip-bg`.
- **Overlays et élévations (5)** : `--claire-overlay-dialog`, `--claire-overlay-drawer`, `--claire-shadow`, `--claire-elevation-low`, `--claire-elevation-raised`.
- **Avatar et effets (4)** : `--claire-avatar-border`, `--claire-avatar-shadow`, `--claire-effect-glow`, `--claire-effect-satin`.
- **Danger (5)** : `--claire-danger`, `--claire-danger-text`, `--claire-danger-background`, `--claire-danger-border`, `--claire-danger-on`.
- **Succès (4)** : `--claire-success`, `--claire-success-text`, `--claire-success-background`, `--claire-success-border`.
- **Scrollbars et lien Telegram (4)** : `--claire-scrollbar-track`, `--claire-scrollbar-thumb`, `--claire-scrollbar-hover`, `--claire-telegram-link`.

Deux variantes sont publiques : `controls: solid | outline | soft` et `effects: none | glow | satin`. Toute autre clé ou valeur est refusée. Les variantes réutilisent les styles communs et [`frontend/styles/variants.css`](frontend/styles/variants.css), sans sélecteur propre à chaque thème. La coloration du code suit également les tokens sémantiques du thème.

Les autres variables CSS internes, notamment celles des dimensions du widget, ne sont pas automatiquement des tokens publics d'agent.

### Bascule vers les addons SQL

1. **Les variantes locales des assistants et workflows ne sont pas importées** (pour les thèmes, voir la procédure suivante). Sauvegardez les anciens fichiers et la base. Suspendez les soumissions, videz ou arrêtez les travaux en cours et prenez une sauvegarde cohérente avant migration.
2. Retirez les montages dédiés aux addons sans effacer les anciens répertoires hôtes. Exécutez `./console migrations:migrate` avec la nouvelle version, puis déployez ensemble HTTP, frontend, SSE et workers. Régénérez les caches DI et routes.
3. Vérifiez le SSO et les six assistants `calliope`, `claire`, `coach`, `einstein`, `thanos`, `waifu` ainsi que les workflows `flux` et `zit`. Recréez manuellement les variantes souhaitées. Les éditions SQL s'appliquent au prochain travail sans redémarrage ; rechargez les interfaces ouvertes. Relancer les migrations ou les workers ne réinstalle pas un exemple supprimé.
4. Pour revenir en arrière, arrêtez les soumissions et sauvegardez les nouvelles éditions avant de restaurer l'ancienne version, ses montages et la sauvegarde cohérente. Aucune conversion automatique vers YAML.

Lors d'un changement de configuration ou de code/DI, videz aussi le cache compilé **avant** le redémarrage. `cache:init` génère les proxies Doctrine : ce n'est pas une commande de rechargement des thèmes. Vider le cache disque ne recharge pas les instances déjà actives ; hors debug, le bootstrap web reconstruit le conteneur DI compilé.

### Bascule vers les thèmes SQL

1. Suspendez les écritures administratives et retirez le service du trafic. Sauvegardez la base et les YAML **avant** de remplacer l’ancienne version. Rendez les fichiers `*.yaml` locaux accessibles à la commande de migration sous `themes.path` ([réglage](config/settings/themes.php), `config/themes` par défaut). Vérifiez les montages et ne masquez pas le nouveau `contract.json`.
2. Avec la nouvelle version, exécutez `./console migrations:migrate`. `Version20261224210000` crée `theme`. `Version20261224210100` compare les YAML à [l’instantané des six originaux](migrations/Version20261224210100/), importe les modifications et thèmes supplémentaires valides sans écraser un slug déjà en SQL, puis vérifie tous les assistants, actifs ou non.
3. Les objets sans différence effective deviennent un slug (`cyberpunk` sans `preset`). Chaque personnalisation effective devient un thème actif indépendant `brain-…` contenant l’ancien rendu fusionné. La conversion incrémente la version des assistants modifiés dans la même transaction que l’import. Si une donnée est invalide ou une référence indisponible, gardez le service fermé, corrigez la source signalée et relancez la commande. La table peut déjà exister ; ne la supprimez pas.
4. Contrôlez `./console migrations:status`, les slugs, états et versions (`SELECT slug, active, version FROM theme ORDER BY slug`) et les références `theme` des définitions `addon` de famille `brain`. Chaque slug doit être actif ; une clé omise utilise `cyberpunk`. Comparez les thèmes personnalisés aux sauvegardes. Une fois la migration enregistrée, les modifications des YAML ne sont plus importées.
5. Déployez ensemble frontend, HTTP, SSE et workers. Videz les caches DI et routes avec `./console cache:clear`, redémarrez les processus et laissez le bootstrap les reconstruire. Avant réouverture, contrôlez les usages dans **Thèmes**, le chat et `/embed`, notamment les profils convertis et le choix par défaut.

**Retour arrière :** suspendez à nouveau les écritures et sauvegardez la base après migration. Conservez la table `theme` et ses éditions : les deux migrations sont irréversibles. Avant de réactiver l’ancienne version, exportez chaque thème SQL créé ou modifié nécessaire aux assistants (y compris les `brain-…` et `cyberpunk`) dans son ancien répertoire sous `<slug>.yaml`, avec `tokens` et `variants` à la racine, sans métadonnées. Vérifiez chaque référence et les deux rendus. Ne restaurez pas une ancienne base par-dessus les éditions récentes.

## Widget embarqué

Le widget utilise les mêmes composants et fonctions de chat que l'application normale. Il apparaît replié sous forme d'avatar, puis s'ouvre en panneau de conversation au clic.

Chargez le bundle depuis votre instance et transmettez un jeton obtenu par le parcours d'authentification du site hôte :

```html
<div id="claire-root"></div>
<script src="https://claire.example.com/js/embed.js"></script>
<script>
  async function mountClaire(ssoAccessToken) {
    await window.claireEmbed({
      baseUrl: 'https://claire.example.com',
      target: '#claire-root',
      ssoToken: ssoAccessToken,
      ssoTokenType: 'access_token'
    });
  }
  // Appeler mountClaire avec le jeton de l'utilisateur connecté.
</script>
```

Ne placez pas de jeton permanent dans une page publique. Le fournisseur OIDC doit autoriser l'échange : un access token exige notamment une audience Claire et un client émetteur accepté par `OPENID_ACCESS_TOKEN_CLIENT_IDS`. Les ID tokens utilisent `ssoTokenType: 'id_token'` et sont également validés côté serveur. Configurez les origines CORS de Claire pour les sites hôtes.

Vous pouvez aussi fournir `token` avec un JWT de référence Claire du nouveau format, jamais un jeton SSO implicite. Chaque échange SSO crée une session distincte. Le widget conserve son credential en mémoire uniquement, sans cookie remember ni stockage sur l'origine du site hôte.

| Élément | Rôle |
| --- | --- |
| `POST /auth/embed/exchange` | Échange le jeton SSO contre une session Claire. |
| `GET /embed` | Renvoie le bootstrap JSON authentifié, pas une page HTML. |
| `window.claireEmbed(...)` | Initialise le widget ; remplace l'instance précédente si nécessaire. |
| `window.destroyClaireEmbed()` | Démonte le widget et ferme ses flux et timers. |
| [`public/embed.html`](public/embed.html) | Page de test d'intégration. |

Le Custom Element `<claire-chat-widget>` utilise un Shadow DOM. Le bundle ne remplace pas `window.fetch` et n'écrit pas la configuration sur `document.body`. Fournissez un `target` existant pour monter le widget à l'emplacement prévu.

## Telegram

### Configurer le bot

Créez un bot avec BotFather, puis configurez `TELEGRAM_BOT_TOKEN` et un `TELEGRAM_WEBHOOK_SECRET` robuste. Sans secret webhook, le contrôle historique est désactivé ; lorsque `CLAIRE_STOP_ENABLED=true`, les webhooks sans secret configuré sont refusés. Renseignez aussi `TELEGRAM_BOT_USERNAME` pour reconnaître `/stop@nomdubot`. L'URL publique de Claire doit être accessible à Telegram.

Après application de l'environnement et des migrations :

```bash
docker compose -f docker/compose.yml exec --user www-data claire \
  ./console telegram:webhook --set
docker compose -f docker/compose.yml exec --user www-data claire \
  ./console telegram:webhook --info
docker compose -f docker/compose.yml exec --user www-data claire \
  ./console telegram:set-commands
docker compose -f docker/compose.yml exec --user www-data claire \
  ./console telegram:menu-button --set
```

Les commandes `telegram:webhook` et `telegram:menu-button` acceptent aussi `--delete` et `--info`. Le webhook est construit à partir de `BASE_URL`.

### Associer un utilisateur

Dans l'interface web, ouvrez la configuration Telegram et renseignez votre **identifiant utilisateur numérique**, pas votre `@username`. Il doit être unique. Effacez le champ et enregistrez pour dissocier le compte.

Le bot accepte les commandes `/start`, `/help`, `/brain` et `/comfyui`, ainsi que `/stop` lorsque l'arrêt coopératif est activé, et les messages, photos et documents. Les voix et fichiers audio entrants sont transcrits lorsque l'audio Mistral est configuré ; le bot peut aussi répondre en audio.

La Mini-App permet de gérer les préférences, choisir une voix, ouvrir une nouvelle conversation et reconstruire la mémoire durable. C'est une interface de configuration liée au compte, pas une copie complète du chat web.

## API et authentification

Claire expose une **API applicative**. La compatibilité OpenAI concerne le fournisseur LLM et la forme des routes audio, pas une implémentation générale de `/v1/chat/completions`.

### Sessions et ressources

| Mécanisme | Utilisation |
| --- | --- |
| Connexion web | `GET /auth/sso`, puis retour sur `GET /auth/callback`. |
| JWT de référence | Envoyé dans `X-Claire-Auth: Bearer <token>`, jamais dans l'URL. Le format nu est refusé. |
| État / renouvellement | `GET /auth/status` ne crée aucune session ; `POST /auth/refresh` renouvelle le credential. Ces deux routes ne comptent pas comme activité. |
| Échéances | `X-Claire-Token` contient le credential finalisé. `X-Session-Token-Expires-At`, `X-Session-Idle-Expires-At` et `X-Session-Absolute-Expires-At` contiennent les expirations serveur Unix en secondes. `X-Session-Token-Refresh-At` indique quand renouveler le credential, sans expirer la session. |
| Connexion persistante | Cookie web/PWA `Secure`, `HttpOnly`, `SameSite=Lax`, associé à Redis ; limite absolue de sept jours. |
| Restauration / déconnexion | `POST /auth/remember` sans ancien credential ; HTTPS, même origine et `X-Claire-Remember: 1` requis ; `Sec-Fetch-Site` doit être absent ou `same-origin`. `POST /logout` révoque la session courante et son remember lié ; un widget peut se déconnecter par Bearer sans cookie. |
| Fichiers et SSE | Jetons dédiés obtenus via `POST /auth/resource-token`. Seuls ces jetons limités sont prévus dans le paramètre d'URL `token`. |

Les sessions HTTP utilisent `semhoun/slim-session` et un stockage Redis serveur sous bail : JWT de 24 heures, inactivité de 24 heures, limite absolue de sept jours. Redis est indispensable à chaque validation ; une signature seule n'authentifie jamais. Une restauration remember crée une nouvelle session bornée par l'échéance initiale du cookie, sans prolongation, via l'API native `absoluteExpiresAt`. Une nouvelle authentification utilise `startNew()` sur le contexte suivi par le middleware. Le client utilise les échéances serveur, dont `tokenRefreshAt`, pas le décodage local du JWT. La fenêtre de renouvellement est configurable via `SESSION_REFRESH_BEFORE_EXPIRE` (une heure par défaut), et l'intervalle minimal via `SESSION_REFRESH_MIN_INTERVAL` (30 secondes par défaut). La bibliothèque reçoit explicitement cette fenêtre plutôt que d'appliquer son défaut à mi-vie.

La session d'authentification ne doit pas être confondue avec le `sessionId` d'un flux SSE, qui identifie le canal du client. Les capacités de ressources sont limitées à 300 secondes, à leur portée et à leur session d'origine vivante, y compris pour un widget sans remember. Les anciens mini-tokens et les JWT de session placés dans les URL de ressources ne sont pas acceptés.

Un `401` impose une nouvelle authentification ou une restauration normale explicite ; un `403` signale un refus d'autorisation, un `409` un conflit et un `503` une indisponibilité du stockage/bail. Ne rejouez pas automatiquement les opérations métier. Un échec réseau du logout ne confirme pas la révocation, même si le credential local a été effacé.

Lors du déploiement de cette migration, livrez frontend, HTTP, workers et daemon SSE ensemble, fermez les flux existants, redémarrez les processus longs et régénérez les caches DI/routes. Tous les utilisateurs et intégrateurs doivent se reconnecter : aucun ancien JWT, remember ou stockage local n'est converti. Le namespace de session est isolé par déploiement, sur une connexion Redis dédiée sans préfixe automatique ni sérialiseur. N'effacez aucune clé Redis non identifiée ; laissez expirer les anciens remember. Un retour arrière impose aussi une reconnexion. Surveillez `401`/`409`/`503`, conflits de bail et fermetures SSE sans journaliser les credentials. Telegram et les instantanés des jobs restent indépendants de ces sessions HTTP.

### Envoyer un message

1. Créez une conversation avec `POST /history/new` et récupérez `threadId` et `sessionId`. Pour reprendre une conversation, fournissez votre identifiant de canal client `sessionId` à `GET /history/open/{threadId}?sessionId=SESSION_ID` : cette route ne renvoie que `threadId`, elle ne crée pas de `sessionId` pour vous.
2. Demandez un jeton de ressource pour ce couple `threadId` / `sessionId` et conservez le même canal pour le flux et les messages.
3. Ouvrez le flux SSE et, pour une nouvelle conversation, attendez la fin de l'initialisation : `chat.snapshot` avec `responding: false`.
4. Envoyez le message ; la réponse finale arrivera sur le flux, pas dans la réponse HTTP du POST.

Exemple avec les identifiants et le JWT obtenus lors de ces étapes :

```bash
curl 'https://claire.example.com/brain/messages' \
  -H "X-Claire-Auth: Bearer $CLAIRE_SESSION_TOKEN" \
  --data-urlencode 'message=Bonjour Claire !' \
  --data-urlencode "threadId=$THREAD_ID" \
  --data-urlencode "sessionId=$SESSION_ID"
```

Réponse d'acceptation, statut **202** :

```json
{"threadId":"...","messageId":"assistant-message-...","submissionId":"...","accepted":true}
```

La création de conversation est elle-même asynchrone et renvoie `{threadId, sessionId}`. Une conversation occupée ou supprimée peut produire un conflit `409` lors de l'envoi. Des pièces jointes peuvent être transmises avec `file_ids[]` ou `upload_files[]`.

Le client peut transmettre un `submissionId` pour corréler l'envoi et son résultat durable. La route authentifiée `GET /brain/turn/{submissionId}`, limitée au propriétaire, expose notamment `turnStatus` et `rollbackConfirmed`. En cas de réponse réseau incertaine, vérifiez ce résultat plutôt que de renvoyer automatiquement le message : un `404` peut simplement indiquer que le tour n'est pas encore journalisé.

Pour obtenir un jeton de ressource, envoyez à `POST /auth/resource-token`, avec `X-Claire-Auth`, un corps JSON tel que :

```json
{
  "resources": [
    {"type": "file", "fileId": "FILE_ID"},
    {"type": "stream", "threadId": "THREAD_ID", "sessionId": "SESSION_ID"}
  ]
}
```

Une portée unique peut aussi être fournie directement. La réponse contient `{token, expiresAt}`. Le jeton dure au plus 300 secondes ; un lot accepte au plus 32 portées et 4000 octets sérialisés. Renouvelez les jetons expirés et ne les transmettez pas à des URL tierces.

Le flux s'ouvre sur :

```text
GET /brain/stream?threadId=THREAD_ID&sessionId=SESSION_ID&token=RESOURCE_TOKEN
```

### Routes principales

Les routes applicatives exigent une session ou, pour les ressources concernées, un jeton dédié. Le healthcheck et le manifeste sont publics. Les déclarations HTTP sont regroupées dans [`config/routes/`](config/routes/) ; le flux SSE est servi séparément par le daemon.

| Domaine | Routes |
| --- | --- |
| Santé | `GET /health` |
| Historique | `GET /history/count`, `GET /history/list`, `GET /history/open/{threadId}` |
| Conversations | `POST /history/new`, `DELETE /history/exchange/last`, `DELETE /history/delete/{threadId}` |
| Messages | `POST /brain/messages`, `POST /brain/audio` |
| Arrêt exact d'une génération | `POST /brain/stop` avec `{ "threadId": "THREAD_ID", "generationId": "GENERATION_ID" }`, lorsque disponible |
| Résultat d'un envoi | `GET /brain/turn/{submissionId}` |
| Fichiers | `GET /files/count`, `GET /files/list`, `GET /files/serve/{id}` |
| Gestion des fichiers | `POST /files/upload`, `POST /files/upload_rag`, `DELETE /files/delete/{id}` |
| Consultation RAG | `GET /rag/list`, `GET /rag/count`, `GET /rag/segments/{id}` |
| Gestion RAG | `POST /rag/upload`, `POST /rag/text`, `POST /rag/url`, `POST /rag/toggle/{id}`, `DELETE /rag/delete/{id}` |
| Préférences | `POST /config/audio`, `POST /config/brain_avatar`, `POST /config/long_term_memory`, `POST /config/long_term_memory/rebuild` |
| Mémoire sémantique | `POST /config/semantic-memory` avec `{ "enabled": true }`, `POST /config/semantic-memory/clear` |
| Audio | `POST /v1/audio/transcriptions`, `POST /v1/audio/speech` |

`/files/serve/{id}` sert images, audio, PDF et autres fichiers. L'ancienne route `/files/img_serve/{id}` est supprimée.

### Routes audio

`POST /v1/audio/transcriptions` accepte un multipart avec `file` et `model`, et les formats de réponse `json`, `verbose_json` ou `text`. Les extensions acceptées incluent WAV, MP3, FLAC, OGG et WebM.

`POST /v1/audio/speech` accepte `input`, `model`, `voice` et éventuellement `response_format`. La voix doit appartenir à la liste serveur. Cette route synchrone produisant un seul fichier reste limitée à 4096 caractères Unicode ; ni streaming audio, ni instructions de synthèse, ni vitesse différente de `1.0` ne sont pris en charge. Un service audio non configuré renvoie `503`.

Dans le chat, les textes longs sont nettoyés du Markdown puis découpés en segments d'au plus 4096 caractères, de préférence aux frontières de phrase ou de mot. Un job de coordination distribue chaque segment à un job de génération distinct. Les limites de protection sont de 4 Mio de texte brut et de 256 segments par demande ; un dépassement produit une erreur explicite, jamais une troncature. L'API synchrone et l'outil de génération d'un fichier MP3 ne sont pas concernés par ce découpage.

Chaque événement `chat.audio.ready` contient un segment Base64, le même `audioRequestId`, un `chunkIndex` commençant à zéro et le nombre total `chunkCount`. Le client attend tous les segments, ignore les doublons, puis les lit successivement dans l'ordre, sans concaténer les fichiers MP3. Une erreur de segment termine la demande et invalide ses autres segments. Le bouton reste désactivé pendant la génération, puis la lecture démarre si le navigateur l'autorise. Déployer ensemble HTTP, workers et frontend/embed pour ce protocole.

Pendant la lecture, une commande pause/reprise conserve la position dans le segment courant et la suite de la séquence. L'arrêt reste disponible séparément, y compris pendant la pause ; une nouvelle lecture après arrêt repart du début sans régénérer l'audio déjà reçu.

## Architecture

```text
Navigateur / widget / Telegram
              |
       FrankenPHP + Caddy
         |             |
    API Slim 4     /brain/stream
         |             |
         |       Daemon SSE ReactPHP
         |        |             |
         |   Redis Pub/Sub   Backend Slim interne
         |
     Queue Redis --> Workers --> LLM et outils externes
                         |
                    SQL + fichiers
```

Le shell HTML est préparé par `VueShell`. `ChatDataRenderer` fournit les données HTTP/SSE ; Vue rend les messages, le Markdown et les outils. Les styles partagés sont compilés pour le web et inclus dans le Shadow DOM du widget. Il n'y a ni htmx ni chargement dynamique de feuilles CSS d'agents.

Le routage Caddy livré réserve `127.0.0.1:8081` au daemon SSE et `127.0.0.1:8082` au backend Slim interne. Ces listeners ne doivent pas être publiés. Dans Docker, l'entrypoint génère un `SSE_INTERNAL_SECRET` aléatoire à chaque démarrage et le partage entre processus ; il remplace une éventuelle valeur existante, sans l'écrire sur disque ni la journaliser.

Le transport SSE utilise Redis Pub/Sub **sans persistance ni rejeu `Last-Event-ID`**. Une reconnexion obtient un nouveau jeton et un snapshot SQL. Une demande audio perdue doit être relancée manuellement.

### Réglages SSE

Les limites détaillées sont définies dans [`config/settings/sse.php`](config/settings/sse.php). Elles sont chargées au démarrage ; toute modification exige un redémarrage.

| Variables | Défauts / rôle |
| --- | --- |
| `SSE_DURATION` | Connexion autorisée pendant `1800` s, maximum `86400`, indépendamment de l'expiration du JWT d'ouverture. |
| `SSE_CHECK_INTERVAL`, `SSE_KEEPALIVE` | Contrôles de génération/révocation et maintien de connexion ; `15` s chacun. |
| `SSE_HTTP_TIMEOUT` | Appels internes ; `10` s. |
| `SSE_MAX_CONNECTIONS` | `1000` connexions par daemon. |
| `SSE_MAX_HTTP_REQUESTS`, `SSE_MAX_REDIS_COMMANDS` | Concurrence des appels internes ; `16` et `64`. |
| `SSE_MAX_PENDING_EVENTS` | `256` événements en attente par connexion. |
| `SSE_MAX_CLIENT_BUFFER`, `SSE_MAX_GLOBAL_BUFFER` | Budgets de tampon ; `16777216` et `134217728` octets. |
| `SSE_WRITE_TIMEOUT`, `SSE_SHUTDOWN_TIMEOUT` | Client lent et arrêt du daemon ; `15` et `5` s. |

## Exploitation et mises à jour

### Déployer une nouvelle version

Consultez le [CHANGELOG](CHANGELOG.md) et privilégiez une version d'image identifiée pour vos déploiements reproductibles.

1. Sauvegardez la base SQL, les fichiers, les agents locaux, les YAML de thèmes et Redis selon une procédure cohérente avec les traitements en cours. Pour le premier import, suivez la [bascule vers les thèmes SQL](#bascule-vers-les-thèmes-sql) avant de remplacer les fichiers locaux.
2. Retirez le service du trafic et arrêtez les anciens workers avant de modifier le schéma ou le code.
3. Déployez la nouvelle version. Dans un environnement de maintenance utilisant le nouveau code et les mêmes volumes, exécutez `./console cache:clear`, `./console migrations:migrate --no-interaction`, puis `./console app:generate-proxies`.
4. Redémarrez ensemble le web, le daemon SSE et les workers avec la nouvelle configuration. Après modification de l'environnement Compose, recréez les conteneurs : un simple `restart` n'applique pas de nouvelles variables.
5. Vérifiez le statut des migrations, le SSO, une conversation avec streaming et les intégrations utilisées, puis rouvrez le trafic et rechargez les clients.

Pour `Version20261225213000`, suspendez les écritures, sauvegardez et testez la restauration conjointe de la base et du volume. Prévoyez l’espace pour la copie transitoire et vérifiez que le web et la console partagent `DATA_PATH/avatars` en lecture et écriture hors racine web. Le compte SQL de migration doit pouvoir créer une table temporaire pour vérifier les sources avant le retrait de `addon.avatar`.

La migration Doctrine importe automatiquement les portraits fournis et personnalisés, y compris ceux des agents inactifs. Elle tente de télécharger chaque ancienne URL publique distincte une fois (10 secondes maximum par URL). Exécutez la migration avec la console, pas uniquement son export SQL. Vérifiez les avertissements avant réouverture. Les sources en échec restent dans `avatar_import_pending` jusqu’au remplacement ou au retrait explicite du portrait dans l’éditeur. Pour revenir en arrière, restaurez ensemble la version précédente, la base et le volume en tenant compte des écritures postérieures à la sauvegarde.

Déployez producteurs, daemon, proxy et frontend ensemble. Un rollback doit restaurer un ensemble cohérent, en tenant compte des migrations SQL. Prévoir une courte interruption avec reconnexion ; ne videz pas Redis pour effectuer la migration SSE, les anciennes listes expirent seules.

La migration `Version20260917000000` crée le journal durable `chat_turn` et ajoute les champs de révision et de tour courant à `chat_history`. Elle doit être appliquée avant la reprise des traitements avec le nouveau code. Sa migration inverse supprime le journal et ses informations de récupération.

Pour une migration depuis les versions antérieures à 2.1, appliquez notamment les migrations créant le journal `telegram_generation`, remplacez les styles d'agents `css` / `CSS` par `theme` / `THEME` et adaptez les clients aux jetons de ressources ainsi qu'à `/files/serve/{id}`.

### Bascule Neuron AI 4

La version **2.2.0** migre vers Neuron AI **4.0.0**, fixé par le lock Composer. Les migrations `Version20260930000000` à `Version20260930000300` ajoutent le transcript canonique `stored_messages`, les demandes d'arrêt, le registre de consentement/extraits sémantiques et les cibles Telegram. Conservez `CLAIRE_STOP_ENABLED=false` et `SEMANTIC_MEMORY_ENABLED=false` pendant la bascule. Les migrations restent obligatoires même avec ces deux options désactivées.

1. Suspendez les nouvelles soumissions. Laissez terminer les tours actifs ou récupérez leurs checkpoints sans relancer d'inférence.
2. Arrêtez les anciens workers et sauvegardez SQL ainsi que les fichiers vectoriels. Ne mélangez pas des workers v3 et v4.
3. Déployez ensemble code, `composer.lock`/vendor et bundles frontend ; appliquez les migrations additives en maintenance, puis régénérez les caches/proxies nécessaires.
4. Redémarrez HTTP, workers et daemon SSE avec la même version. Vérifiez une ancienne conversation, un nouveau tour avec outil/fichier, le widget et Telegram avant de rouvrir les soumissions.
5. Activez ensuite l'arrêt et vérifiez un arrêt avec texte partiel, sa reconnexion et le tour suivant. Activez la disponibilité de la mémoire seulement après vérification de son modèle et de sa dimension ; le consentement utilisateur reste désactivé par défaut.

Pour Telegram, vérifiez `TELEGRAM_WEBHOOK_SECRET` avant d'activer l'arrêt, puis relancez `./console telegram:set-commands` pour publier `/stop` dans le menu du bot. Réexécutez cette commande après tout changement de disponibilité de l'arrêt.

Les anciens fichiers RAG `.store` restent directement lisibles : aucune conversion ni nouvelle facturation d'embeddings n'est requise. Les checkpoints v1 restent récupérables ; les nouveaux checkpoints v2 incluent le transcript canonique.

Avant réouverture, un retour arrière restaure release, lock et sauvegardes cohérentes. **Après de nouvelles écritures v4, ne revenez pas simplement au vendor v3** : `__meta`, le transcript canonique et l'état `stopped` ne sont pas garantis lisibles par l'ancienne version. La migration `Version20260930000000` est explicitement irréversible. Préférez un correctif en avant. Une restauration perdant des données nouvelles nécessite une décision explicite ; ne lancez pas automatiquement les migrations inverses destructrices.

### Queue et diagnostic

Redis et au moins un worker sont requis pour le chat web, le widget, l'audio asynchrone et Telegram. L'image supervise déjà les workers et les recycle selon leurs limites de durée et de jobs. Hors Docker, fournissez votre propre supervision ; les extensions PHP `pcntl` et `posix` sont nécessaires au renouvellement des baux.

Pour un worker ponctuel au premier plan :

```bash
./console queue:work --max-jobs=100 --max-time=3600 --timeout=5
```

Les jobs sont réservés avec un bail renouvelable, retentés lorsque cela est sûr et conservés en dead-letter en cas d'échec non récupérable. Une génération ayant déjà tenté des outils n'est pas rejouée aveuglément.

**Rétention Redis.** Les états `queued` et `running` restent sans expiration, même lorsqu’une nouvelle génération remplace un état terminé. Les erreurs non résolues et les suppressions non confirmées restent également sans expiration. Ces règles concernent les métadonnées Redis, pas l’historique SQL ni les sessions.

Les workers suppriment immédiatement les jobs acquittés. Par défaut, après 48 heures depuis la mise en file, un job passe en `dead` sauf si son bail est encore valide. La maintenance supprime le job et sa référence dans la file d’échec 7 jours après la première résolution confirmée. Redémarrer les workers après la mise à jour ; aucune tâche cron supplémentaire n’est nécessaire.

**Anciennes générations sans expiration.** Exécuter d’abord la simulation, puis vérifier les compteurs avant d’appliquer les changements :

```bash
docker compose -f docker/compose.yml exec --user www-data claire \
  ./console redis:cleanup --dry-run

docker compose -f docker/compose.yml exec --user www-data claire \
  ./console redis:cleanup --apply
```

`redis:cleanup` fonctionne en simulation par défaut. Avec `--apply`, la commande ajoute un délai d’expiration aux états `done` et `stopped`, ainsi qu’aux erreurs et suppressions confirmées par le journal SQL. Elle ne supprime aucune clé immédiatement, ne prolonge pas les délais existants et ne traite pas les jobs. Le compteur `skipped` inclut les états actifs ou non vérifiables.

La commande `chat:maintenance` permet de diagnostiquer une conversation sans relancer le LLM ni les outils. Elle fonctionne **en simulation par défaut** :

```bash
docker compose -f docker/compose.yml exec --user www-data claire \
  ./console chat:maintenance --user USER --thread THREAD

docker compose -f docker/compose.yml exec --user www-data claire \
  ./console chat:maintenance --compact --retention-days 7

docker compose -f docker/compose.yml exec --user www-data claire \
  ./console chat:maintenance --compact --retention-days 7 --apply --cursor 0
```

Poursuivez chaque parcours avec le curseur `sql:v1:` renvoyé, via `--cursor`, jusqu'à `0`. Après simulation, recommencez l'application à `0`. La rétention de sept jours n'est pas une tâche planifiée automatiquement.

La compaction efface uniquement les corps des journaux Telegram entièrement confirmés et livrés. Les identifiants anti-rejeu restent en SQL sans expiration ; les journaux actifs, ambigus ou en échec sont conservés. `--user USER --thread THREAD --reconcile --apply` ne marque une génération orpheline en erreur que si l'absence de travail restant est démontrée. Cette garantie suppose que les données de queue Redis n'ont pas été supprimées ou évincées.

### Récupérer les tours interrompus

Les workers tentent périodiquement de récupérer les tours interrompus à partir du journal SQL, sous verrou, sans relancer le LLM ni les outils. Une récupération manuelle est également disponible, **en simulation par défaut** :

```bash
docker compose -f docker/compose.yml exec --user www-data claire \
  ./console chat:maintenance --recover --limit 100

docker compose -f docker/compose.yml exec --user www-data claire \
  ./console chat:maintenance --recover --apply --limit 100 --cursor 0
```

Reprenez le curseur de tour renvoyé jusqu'à `0` ; il est distinct du curseur de compaction. Après simulation, recommencez l'application à `0`. `--recover` ne se combine pas avec `--compact`, `--user`, `--thread` ou `--reconcile`. La simulation compte les lignes parcourues, sans garantir leur récupération effective. Les tentatives anciennes sans checkpoint fiable ne sont pas rétroactivement restaurables.

### Purger les fichiers orphelins

La commande `files:purge-orphans` repère les lignes de fichiers dont le propriétaire ou la conversation associée n'existe plus, ainsi que les fichiers physiques non référencés dans les répertoires de génération et d'upload. Un upload sans conversation reste valide tant que son propriétaire existe. Les données RAG et le stockage Telegram ne sont pas parcourus.

```bash
# Simulation ; ancienneté minimale de 24 heures par défaut
docker compose -f docker/compose.yml exec --user www-data claire \
  ./console files:purge-orphans --min-age-hours 24

# Suppression réelle, uniquement après arrêt effectif de toutes les écritures
docker compose -f docker/compose.yml exec --user www-data claire \
  ./console files:purge-orphans --apply --writers-stopped --min-age-hours 24
```

**Arrêtez les uploads HTTP, les générations et les workers pendant toute la purge.** `--writers-stopped` est une confirmation opérateur : cette option n'arrête aucun processus et ne pose aucun verrou. Sauvegardez les données avant application. Les lignes SQL sont supprimées avant les fichiers physiques ; après un échec partiel, un nouveau passage peut terminer le nettoyage.

### Journaux et sécurité

Le modèle Compose configure les logs console ; la présence d'un collecteur OpenTelemetry n'active pas automatiquement les traces et métriques, dont les exporteurs y valent `none`. Adaptez les exporteurs et l'endpoint à votre infrastructure.

Protégez les secrets, sauvegardes et données d'observabilité. N'exposez pas Redis, les listeners SSE internes ou l'interface de collecte sur Internet. Une restriction CORS contrôle l'accès des navigateurs, pas l'authentification de tous les clients HTTP.

### Traces SQL

Le suivi SQL applicatif est activé automatiquement avec OpenTelemetry via `OTEL_PHP_AUTOLOAD_ENABLED=true`, déjà défini dans les deux fichiers Compose, sauf si `OTEL_SDK_DISABLED=true`. Sans activation d'OpenTelemetry, il reste désactivé. Aucune variable d'activation SQL séparée n'est nécessaire. La limite du texte SQL reste configurable sur HTTP et les workers :

```yaml
SQL_OBSERVABILITY_MAX_QUERY_TEXT_BYTES: 16384
```

Le paquet `open-telemetry/opentelemetry-auto-doctrine` n'est pas installé : le suivi SQL repose uniquement sur l'instrumentation applicative, sans exclusion OTEL supplémentaire. L'auto-instrumentation Slim est conservée. Le template de production conserve ses exporteurs actuels ; ces réglages seuls n'activent pas l'export des traces. Ne changez ni le sampler global ni la configuration OTEL du daemon SSE.

Le scope `claire.sql` produit un span CLIENT par exécution DBAL ou par exécution PDO métier de `UserChatHistory`. Il contient le texte SQL avec placeholders, l'opération et le système SQL, ainsi que le contexte technique identifiable (`request`, `job`, `maintenance`, `cli`). La limite de texte est exprimée en octets, avec troncature UTF-8 valide et attribut de troncature. Aucun paramètre lié, résultat, DSN ou identifiant utilisateur n'est ajouté, et aucun log SQL systématique n'est émis. Les erreurs de ces spans ne contiennent que le type d'exception, sans son message ni sa pile.

**Le SQL brut peut néanmoins contenir des données sensibles dans ses littéraux et commentaires.** Les logs applicatifs existants ne bénéficient pas d'une garantie globale de rédaction. Vérifiez les droits d'accès et la rétention ClickStack avant toute activation hors développement.

La durée couvre l'appel client `execute`/`query`/`exec`, pas la préparation, l'hydratation, la lecture complète des résultats ni toute la transaction. Les appels PDO natifs de `ChatThreadLock` restent exclus : acquisition/libération des verrous, contrôle de possession MySQL et sonde `SELECT 1`. Ce n'est pas une couverture SQL globale. Toutes les exécutions couvertes sont éligibles, y compris la maintenance, mais restent soumises au sampling existant.

Seuls `traceparent` et `tracestate` W3C sont transmis dans les champs techniques Redis, sans baggage ni changement du payload métier. Les retries conservent le parent d'origine, chaque tentative créant un nouveau span `queue.process`. La maintenance effectivement exécutée dispose d'un parent `queue.maintenance`. Les workers tentent un flush des traces et logs après finalisation, sur succès comme sur échec, sans conditionner le résultat métier à son succès ni garantir l'export après SIGKILL.

**Limite du SDK verrouillé :** chaque provider compatible reçoit une seule tentative de `forceFlush()`, mais le SDK 1.15 n'applique pas l'annulation à l'export des batches. `OTEL_EXPORTER_OTLP_TIMEOUT` (millisecondes, 10000 par défaut, surchargeable par signal) limite les requêtes réseau, pas la durée totale du flush : retries et réponses `Retry-After` peuvent l'allonger. Il n'y a donc pas de deadline globale stricte du worker, ni de garantie de délai pour un provider tiers bloquant. Configurez les timeouts et le collecteur en conséquence.

Après déploiement, renouvelez HTTP et les workers selon la procédure habituelle. Comparez des fenêtres ClickStack fixes avant/après : un seul span `claire.sql` par exécution, texte et durée ensemble, absence de doublons Doctrine, filiation HTTP → job → SQL et SQL de maintenance sous son parent. Aucun dashboard ou alerte supplémentaire n'est requis. Désactiver OpenTelemetry via `OTEL_PHP_AUTOLOAD_ENABLED=false` ou `OTEL_SDK_DISABLED=true` désactive également le suivi SQL après renouvellement des processus ; cela affecte aussi les autres signaux OpenTelemetry et ne réactive aucune instrumentation Doctrine. Les champs Redis additionnels peuvent rester jusqu'à expiration des jobs ; aucune migration SQL n'est nécessaire.

## Développement

### Préparer l'environnement

Prévoyez PHP 8.6+, Composer 2, Node.js 24.15+ avec npm, Redis et une base SQL. Le Dockerfile utilise Node 24 pour les builds frontend. Les extensions PHP requises comprennent notamment `curl`, `fileinfo`, `dom`, `libxml`, `pdo`, `redis`, `pcntl` et `posix`, plus le pilote PDO choisi ; Composer vérifie aussi les exigences transitives.

```bash
composer install
composer check-platform-reqs
npm ci
npm run build
```

Exportez les variables décrites dans la [configuration](#configuration), dont `DATABASE_KIND`, et préparez les répertoires de données et `var/` avec les droits d'écriture appropriés. Pour une exécution hors Docker, partagez un `SSE_INTERNAL_SECRET` aléatoire entre le backend et le daemon.

```bash
./console migrations:migrate
./console app:generate-proxies
```

Pour vérifier uniquement les routes HTTP :

```bash
php -S localhost:8080 -t public public/index.php
```

**Ce serveur seul ne fournit pas le chat complet en streaming.** Une installation complète doit aussi lancer `./console queue:work` et `./console sse:serve` dans des processus séparés, servir le backend Slim interne et router `/brain/stream` via Caddy. Prenez l'image Docker et les configurations de [`docker/rootfs/`](docker/rootfs/) comme référence d'assemblage. Le serveur local exige également un fournisseur OIDC acceptant l'URI de retour locale choisie.

### Frontend et tests

| Commande | Effet |
| --- | --- |
| `npm run build` | Vérification TypeScript, build normal dans `public/build/` et bundle autonome `public/js/embed.js`. |
| `npm run dev` | Lance Vite. Le shell PHP charge les bundles construits ; le HMR n'y est pas câblé automatiquement. |
| `npm test` | Tests frontend Vitest. |
| `composer test` ou `vendor/bin/phpunit` | Tests PHP. |
| `composer frontend:check` | Build et tests frontend. |
| `composer rector:check` | Vérification Rector sans application des corrections. |
| `composer insights:check` | Analyse de qualité PHP. |

`composer rector:fix` et `composer insights:fix` appliquent des corrections. **`composer pre-commit` modifie aussi les fichiers** : reconstruction des assets, normalisation des fins de ligne, permissions et corrections automatiques. Ce n'est pas une simple suite de tests ; il nécessite notamment `dos2unix`.

### Repères dans le dépôt

| Chemin | Responsabilité |
| --- | --- |
| [`src/Brain/`](src/Brain/) | Agents, outils et orchestration LLM. |
| [`src/Controller/`](src/Controller/) | Contrôleurs HTTP. |
| [`src/Services/`](src/Services/) | Services applicatifs. |
| [`src/Entity/`](src/Entity/), [`migrations/`](migrations/) | Modèle SQL et migrations Doctrine. |
| [`src/Services/Queue/`](src/Services/Queue/), [`src/Job/`](src/Job/) | Queue et traitements asynchrones. |
| [`frontend/`](frontend/) | Entrées `main.ts` et `embed.ts`, composants Vue et services TypeScript. |
| [`config/`](config/) | Injection de dépendances, routes, réglages et thèmes. |
| [`test/Unit/`](test/Unit/) | Tests PHPUnit. |
| [`docker/`](docker/) | Construction de l'image, entrypoint et supervision. |

Les conventions de contribution sont décrites dans [`AGENTS.md`](AGENTS.md). Pour les migrations, `./console migrations:generate` crée un squelette et `./console migrations:status` affiche l'état. La commande de génération des proxies est `./console app:generate-proxies` ; `./console cache:init` assure également leur génération.

## Dépannage

| Symptôme | Vérifications |
| --- | --- |
| Échec au lancement de Compose | Utiliser `-f docker/compose.yml`, fournir `SESSION_JWT_SECRET` et remplacer les valeurs d'exemple. |
| Connexion SSO impossible | Vérifier découverte OIDC, client, secret éventuel et correspondance exacte de `BASE_URL/auth/callback`. |
| Erreur SQL après installation ou mise à jour | Appliquer les migrations avec le nouveau code avant de remettre les traitements en service. |
| Erreur 500 ou cache impossible à générer | Vérifier les logs, les permissions de `var/` et du répertoire de données, ainsi que le pilote SQL. |
| Message accepté mais aucune réponse | Vérifier Redis, les workers, l'accès LLM et le routage du daemon SSE. Un serveur PHP seul ne suffit pas. |
| Conversation bloquée | Utiliser `chat:maintenance` en simulation ; ne pas purger Redis ni rejouer aveuglément les outils. |
| Flux SSE ou fichier refusé | Renouveler le jeton de ressource et vérifier sa portée exacte ; ne pas envoyer le JWT de session dans l'URL. |
| Widget non authentifié | Vérifier le type de jeton SSO, l'audience, les clients autorisés et les origines CORS. `/embed` requiert une session. |
| RAG indisponible | Configurer un modèle d'embeddings accessible et activer au moins un document. |
| Audio indisponible ou silencieux | Vérifier activation, clé Mistral, modèles, voix et autorisations de lecture du navigateur. |
| ComfyUI absent | Vérifier activation, URL et présence de workflows complets dans le répertoire des extensions. |
| Thème ou agent inchangé | Recharger le client et vérifier le slug actif dans l’administration. Après migration, modifier le thème en base via l’éditeur, pas le YAML. |
| Nouvelle variable non prise en compte | Recréer le conteneur, puis recharger les processus et caches concernés. Un `restart` seul conserve l'ancien environnement. |
| PWA non proposée | Vérifier HTTPS, manifeste JSON public et icônes ; les possibilités d'installation dépendent du navigateur. |

## Licence

Claire est distribué sous [licence MIT](LICENSE).
