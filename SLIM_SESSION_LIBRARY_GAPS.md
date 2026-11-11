# Evolutions de slim-session pour simplifier l'integration Claire

## Etat apres integration du 11 novembre 2026

Claire utilise maintenant la revision
`d403c79338b9a37b5de9a62d9073254b84d0a644` de la bibliotheque. Les sections
suivantes conservent l'analyse historique de `09c0441`, pas la liste des manques
encore presents dans la version actuelle.

| Besoin initial | Etat dans la bibliotheque et dans Claire |
| --- | --- |
| Borne absolue par creation | Disponible via `absoluteExpiresAt`, utilisee directement pour le remember. Factory et horloge figee supprimees. |
| Nouvelle authentification sur le meme contexte | Disponible via `SessionContext::startNew()`, utilise par `HttpSession::create()`. Plus de remplacement de contexte ni d'emission manuelle d'en-tetes dans le pont HTTP. |
| Metadonnees apres authentification complete | Disponibles via `SessionGuard::admission($request)->expiresAt`, utilisees sans reverification du Bearer. |
| Isolation du client navigateur | Corrigee en amont : suppression des seules cles possedees et isolation des clients. Claire conserve son client existant pour le remember, les capacites et le cycle Vue. |
| Finalisation partagee pour callback HTML | Proposition optionnelle non implementee en amont. Claire sauvegarde explicitement avant de generer le credential du bootstrap HTML ; le middleware de la bibliotheque finalise les en-tetes. |

La nouvelle date `tokenRefreshAt`, exposee aussi par
`X-Session-Token-Refresh-At`, pilote maintenant le renouvellement navigateur.
Ce n'est pas une expiration. Claire configure explicitement la fenetre de
renouvellement via `SESSION_REFRESH_BEFORE_EXPIRE` (`3600` secondes par defaut)
et l'intervalle minimal via `SESSION_REFRESH_MIN_INTERVAL` (`30` secondes par defaut) ; le nouveau
defaut de la bibliotheque, a mi-vie, ne remplace pas silencieusement cette
politique applicative.

Le middleware Claire restant adapte les donnees metier, verifie le remember et
sauvegarde l'adaptateur. La bibliotheque suit le meme contexte de bout en bout,
gere les baux et finalise les credentials et metadonnees HTTP.

## Reference et objectif

Analyse initiale de `semhoun/slim-session` a la revision
`09c0441fd3daed1d8a7db9c5ee7d3b57ea1437ac`, verrouillee dans
`composer.lock` lors de la redaction initiale. Les chemins `src/...` et `browser/...` ci-dessous designent
le depot de la bibliotheque, pas celui de Claire.

Objectif : laisser la bibliotheque posseder tout le cycle HTTP, la persistence,
l'emission des credentials et les echeances. Claire doit seulement conserver
ses regles metier et, si necessaire, un adaptateur de donnees.

Les signatures proposees sont des suggestions de conception, pas des API
actuellement disponibles. Aucune modification de la bibliotheque n'est faite
par ce document.

## Ce qui fonctionne deja

- Le middleware verifie le JWT, charge le record serveur et compare son secret
  avec `hash_equals`. `SessionManager::load()` seul n'est pas une authentification.
- Le contexte absent fourni dans la requete sait deja creer une session :
  `SessionGuard::context($request)->create($data)`. Une connexion simple sans
  credential entrant n'exige donc ni remplacement d'attribut ni nouveau manager.
- `saveAndClose()`, `destroy()`, `rotate()`, les baux, les conflits et la
  finalisation HTTP existent deja.
- `activityPolicy` et `excludeActivity()` permettent deja de ne pas compter
  status/refresh comme activite.
- Les en-tetes Bearer, les en-tetes de reponse et les metadonnees d'expiration
  sont deja pris en charge.

**Correction importante : l'absence d'une methode `SessionGuard::attach()`
n'est pas, a elle seule, un manque a corriger.** Le besoin est de faire evoluer
le contexte effectivement suivi par le middleware, sans creer un second cycle
HTTP concurrent. L'integration actuelle de Claire aurait pu reutiliser le
contexte absent pour les creations simples.

## 1. Echeance absolue par creation

### Limite constatee

`SessionConfig::$absoluteLifetime` est une duree globale.
`SessionManager::create()` et `SessionContext::create()` acceptent seulement
les donnees initiales.

Dans `SessionContext::create()`, le temps est lu apres acquisition du bail et
l'echeance vaut `now + absoluteLifetime`. Impossible de demander directement :
"cette nouvelle session doit expirer au plus tard a cet instant precis".

Claire en a besoin pour restaurer une session depuis un remember : si le
remember expire dans deux heures, la nouvelle session ne doit jamais depasser
cette echeance, meme si l'acquisition du bail prend du temps.

### Contournement actuel dans Claire

`src/Services/Session/HttpSessionFactory.php` reconstruit un `SessionConfig`
avec la duree restante, cree un autre manager et fournit une horloge figee.
Cette horloge evite que l'attente du bail prolonge l'echeance. Ce contournement
est fragile et ne doit pas devenir l'API recommandee : il masque aussi le temps
reel aux operations ulterieures de ce contexte pendant la requete.

### Evolution proposee

Ajouter une borne optionnelle aux deux points de creation :

```php
public function create(
    array $data = [],
    ?int $absoluteExpiresAt = null,
): void;
```

Le retour de `SessionManager::create()` resterait un `SessionContext`, comme
aujourd'hui ; la signature ci-dessus illustre celle du contexte.

Apres acquisition du bail, avec l'horloge reelle :

```text
effectiveAbsolute = min(now + config.absoluteLifetime, requestedDeadline)
effectiveIdle     = min(now + config.idleLifetime, effectiveAbsolute)
```

Sans borne explicite, conserver le comportement actuel. Refuser une borne
expiree, notamment si elle expire pendant l'attente du bail. Ne pas creer de
record deja expire et ne jamais permettre de depasser la politique globale.
La borne doit etre calculee par le serveur, pas reprise aveuglement du client.

### Tests attendus

- Une borne plus courte reduit les echeances absolue et idle.
- Une borne plus longue ne depasse pas `config.absoluteLifetime`.
- Une horloge avancee pendant `acquire()` ne prolonge pas la borne demandee.
- Une borne expiree avant ou pendant `acquire()` est refusee, sans fuite de bail.
- Activite, renouvellement et rotation ne prolongent pas cette borne.

## 2. Nouvelle authentification dans le contexte HTTP courant

### Limite constatee

`SessionContext::create()` n'accepte que l'etat `Absent`.
`destroy()` termine dans l'etat `Destroyed` : on ne peut pas ensuite recreer
une session sur cet objet. `rotate()` conserve volontairement `createdAt` et
`absoluteExpiresAt` : ce n'est pas une nouvelle authentification avec un
nouveau cycle absolu.

Par ailleurs, `Http/SessionMiddleware.php::process()` capture le contexte avant
d'appeler le handler et finalise ensuite ce meme objet. Remplacer l'attribut
PSR-7 dans un handler ne change pas cet objet capture.

### Contournement actuel dans Claire

`HttpSession::create()` detruit l'ancienne session ouverte, puis remplace son
contexte interne par un contexte cree par la factory. `HttpSessionMiddleware`
doit alors sauvegarder et finaliser ce nouveau contexte lui-meme, puisque le
middleware de la bibliotheque suit encore l'ancien.

### Evolution proposee

Preferer une operation explicite sur le meme contexte, par exemple :

```php
$context->startNew($data, absoluteExpiresAt: $deadline);
```

Definir precisement son contrat :

- Depuis `Absent`, creer explicitement une session.
- Depuis `Open`, revoquer l'ancienne identite puis creer une nouvelle identite,
  avec de nouveaux secrets et de nouvelles echeances de creation.
- Ne conserver aucune donnee, aucun flash ni secret implicitement.
- Conserver l'identite de l'objet contexte pour que le middleware finalise le
  bon resultat.
- Refuser l'usage apres fermeture, sauf contrat explicite contraire.
- Si la nouvelle creation echoue apres revocation, rester ferme par defaut.
  Ne pas annoncer une atomicite ou un rollback que le stockage ne garantit pas.

Ne pas changer silencieusement la semantique de `rotate()`, qui repond a un
autre besoin. Une alternative est un titulaire de contexte mutable suivi par
le middleware, mais une simple methode d'attachement sur une requete immuable
ne suffit pas.

### Tests attendus

- Le middleware emet le credential de la nouvelle session, jamais de l'ancienne.
- L'ancien credential ne fonctionne plus apres remplacement.
- Aucun ancien secret, flash ou profil n'est preserve sans demande explicite.
- Echec de creation ou sauvegarde : aucun nouveau credential n'est emis.
- Une fermeture anticipee conserve la finalisation HTTP correcte.

## 3. Exposer les metadonnees apres verification complete du JWT

### Garantie de securite indispensable

Il s'agit de ne pas verifier le JWT **une seconde fois**, et non d'exposer les
metadonnees d'un JWT non verifie. Le middleware doit terminer tous les controles
d'authentification avant de transmettre ces informations au handler :

1. Verifier la signature du JWT, son issuer, son audience et ses contraintes
   temporelles, dont l'expiration.
2. Charger la session serveur correspondante et verifier qu'elle est vivante,
   non expiree et conforme au schema attendu.
3. Comparer en temps constant le secret de verification du JWT avec celui du
   record serveur.
4. Seulement apres succes de ces controles, rendre les metadonnees d'admission
   accessibles au code applicatif.

Un JWT signe ne suffit pas si la session a ete revoquee. De meme, le chargement
d'une session par son identifiant ne suffit pas sans comparaison du secret.
Si un controle echoue, ou si le stockage est indisponible, ne pas appeler le
handler avec des metadonnees presentees comme authentifiees.

### Limite constatee

Le middleware detient un `VerifiedToken`, mais ne fournit que le contexte a
l'application. Celui-ci expose les echeances serveur, pas l'echeance du JWT
qui a permis l'admission de cette requete.

Claire reverifie donc le meme Bearer dans son middleware pour obtenir
`expiresAt`, alors que la bibliotheque vient deja de l'authentifier. Cette
seconde verification cryptographique est redondante ; recuperer le resultat
de la premiere ne supprime aucun controle de securite.

Cette echeance sert a borner les capacites fichiers/SSE :

```text
expiration capacite = minimum(
    maintenant + 300 secondes,
    expiration JWT entrant deja verifie,
    expiration session serveur,
    expiration remember eventuel
)
```

Les regles de portee, de proprietaire et de remember restent controlees par
Claire. A l'utilisation de la capacite, la session serveur doit encore etre
valide : les metadonnees d'admission ne remplacent pas ce recontrole.

### Evolution proposee

Exposer un objet immutable de metadonnees d'admission, construit cote serveur
apres les controles ci-dessus, via une API du contexte ou un attribut PSR-7
documente. Au minimum : transport et echeance du credential entrant. Ne pas
exposer inutilement le JWT brut, le secret de verification ou le secret CSRF
dans un DTO destine aux donnees applicatives.

Ce DTO est un resultat interne de l'authentification de la requete courante,
pas un nouveau credential. Ne jamais le construire a partir d'un simple
decodage du payload JWT, ni de valeurs envoyees par le navigateur. Ne pas
l'accepter comme preuve d'authentification sur une autre requete. L'immuabilite
ne garantit pas sa provenance : le contrat doit imposer sa production par le
middleware apres validation, pas seulement la presence d'un attribut PSR-7.

Distinguer clairement le credential entrant du credential eventuellement
renouvele en sortie. Sans credential entrant, ne pas inventer une echeance.

### Tests attendus

- Un JWT invalide, expire, de mauvaise audience ou avec un mauvais secret
  n'atteint pas le handler et ne fournit aucune metadata authentifiee.
- Une session absente, revoquee ou expiree, ou une panne du stockage, ne permet
  pas de contourner les controles avec des metadonnees fournies par le client.
- Une requete valide donne acces a l'echeance effectivement verifiee du JWT
  entrant, sans seconde verification du meme JWT dans l'application.
- Une requete admise avec un JWT presque expire conserve cette echeance
  d'admission meme si la reponse emet un JWT renouvele : les deux echeances
  ne sont pas interchangeables pour borner une capacite.

## 4. Credential finalise pour un callback HTML

### Limite constatee

La finalisation HTTP est privee dans `SessionMiddleware`. Le handler n'obtient
pas le credential qui sera emis apres son retour.

Dans le transport header, une navigation HTML ne peut pas lire les en-tetes
de sa propre reponse comme un `fetch`. Claire transmet donc le credential au
bootstrap de la page callback, jamais dans l'URL.

Aujourd'hui `AuthController::callback()` sauvegarde puis appelle directement
`JwtService::issue()`. Le pont HTTP peut ensuite emettre un credential une
seconde fois dans les en-tetes. Cela fonctionne, mais disperse la finalisation.

### Evolution proposee, optionnelle

Fournir un service de commit/finalisation reutilisable par le middleware et
par une application qui doit rendre un callback HTML. Il pourrait retourner
un resultat immutable contenant le credential et ses metadonnees publiques.

Garanties requises : emission seulement apres sauvegarde reussie, aucune
emission apres destruction ou echec, reutilisation du meme resultat si le
middleware finalise ensuite la reponse. Les noms d'en-tetes et le transport
doivent continuer a venir de `HttpConfig`, pas de constantes applicatives.

Ne pas exposer simplement `finalize()` en public sans ces garanties. Une
alternative applicative valable est un transfert a usage unique suivi d'un
echange HTTP ; ce serait un autre choix d'architecture, pas une fonction
obligatoire de la bibliotheque.

## 5. Isolation du client navigateur

### Probleme constate

Dans `browser/src/index.ts`, `clearStorage()` appelle
`globalThis.sessionStorage.clear()` et invalide les autres clients recenses
dans `liveClients`. `persistToken()` peut aussi appeler `storage.clear()` lors
de la sortie de quarantaine.

Un teardown, une expiration ou un logout peut ainsi effacer les donnees du
site hote et deconnecter des instances independantes. Cela empeche Claire
d'utiliser ce client tel quel dans son widget. Ce probleme est distinct du
middleware PHP.

### Evolution proposee

- En mode memoire, ne jamais lire, ecrire ou nettoyer le stockage de l'origine.
- En mode `sessionStorage`, ne supprimer que les cles possedees par le client.
- Limiter la quarantaine a ces cles, sans nettoyage global de l'origine.
- Ne pas invalider tous les clients du module. Si une coordination est voulue,
  la rendre explicite et la limiter a la meme identite de session/stockage.
- Garder la distinction entre teardown local et revocation serveur confirmee.

Tester deux clients independants, une cle du site hote, un stockage inaccessible,
un logout concurrent avec un refresh et une reponse tardive apres teardown.
La cle hote et l'autre client doivent rester intacts.

## Ce qui doit rester dans Claire

- `SessionManagerInterface`, les cles metier litterales, la fusion des valeurs
  et l'adaptation du format des flashs sont des contrats Claire.
- L'utilisateur authentifie, ses preferences, OIDC, le remember et ses regles
  HTTPS/origine/Fetch Metadata sont des politiques applicatives.
- Les capacites fichiers/SSE, leurs scopes et les controles de proprietaire
  ne doivent pas etre integres comme fonctions metier de la bibliotheque.
- Telegram, les snapshots de jobs, la mise en page du callback et le choix
  des origines CORS autorisees restent applicatifs.

## Priorite et resultat attendu

1. Ajouter la borne absolue par creation et ses tests d'attente de bail.
2. Ajouter le remplacement explicite sur le contexte suivi par le middleware.
3. Exposer les metadonnees publiques du credential d'admission.
4. Corriger l'isolation du client navigateur avant son adoption dans un widget.
5. Envisager la finalisation partagee du callback HTML si ce besoin est retenu.

Apres les trois premiers points, Claire pourra retirer la factory avec horloge
figee, la reverification du Bearer et la branche d'emission manuelle du nouveau
contexte dans `HttpSessionMiddleware`. Le quatrieme permet d'envisager le client
navigateur de la bibliotheque, sans imposer son adoption.

Un petit middleware d'adaptation et de verification du remember peut rester
legitime. L'objectif n'est pas de supprimer artificiellement toute integration,
mais de ne plus dupliquer la persistence et la finalisation de la bibliotheque.
