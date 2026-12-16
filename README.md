# ALX Booking — réservation de rendez-vous synchronisée Google Agenda

Module maison ALXCOMM. Premier site : Les Intérieurs de Charlène.
WordPress ≥ 6.5, PHP ≥ 8.1 (extension `openssl`). **Aucune dépendance, aucun build** : on dépose le dossier et on l'active.

## Parcours

```
Visiteur                               Site                                  Google Agenda de Charlène
────────                               ────                                  ─────────────────────────
1. Type + lieu + date + horaire  ──▶  vérifie le créneau (sans cache)  ──▶  freeBusy
2. Coordonnées + « Envoyer »      ──▶  RDV « En attente »               ──▶  événement jaune « [À valider] … »
                                       e-mail accusé au client
                                       e-mail à Charlène [Accepter] [Refuser]
3. Charlène clique « Accepter »   ──▶  RDV « Confirmé »                 ──▶  événement vert, titre normal
                                       e-mail de confirmation + .ics au client
   … ou « Refuser »               ──▶  RDV « Refusé »                   ──▶  événement supprimé
                                       e-mail au client (lien pour rechoisir)
```

Le créneau est bloqué **dès la demande** : pas de double réservation pendant que Charlène décide.

## Règles de disponibilité

Un créneau est proposé s'il :
- tient dans les horaires d'ouverture du jour (plusieurs plages possibles : `09:00-12:00, 14:00-18:00`) ;
- respecte le délai minimal (48 h par défaut) et l'horizon (90 jours) ;
- ne chevauche ni un événement Google Agenda, ni un RDV du site en attente ou confirmé ;
- laisse le **temps de trajet** (rendez-vous à domicile, 45 min par défaut) avant et après, par rapport aux autres engagements. Le trajet peut déborder des horaires : un RDV à 9 h reste possible ;
- ne dépasse pas le maximum de rendez-vous par jour (2 par défaut).

Congés, rendez-vous perso, chantiers : Charlène les bloque **dans Google Agenda**, le site les respecte automatiquement (cache 5 min, revérifié sans cache au moment de réserver).

## Installation

1. Copier `alx-booking/` dans `wp-content/plugins/` puis activer.
2. **Rendez-vous › Calendriers** : modifier le calendrier n°1 (types, durées, lieux, horaires, règles, e-mails), ou en ajouter d'autres.
3. Insérer le calendrier sur une page avec son shortcode, ou avec le bloc **Réservation de rendez-vous** (choix du calendrier dans la barre latérale), puis choisir cette page dans « Page de réservation » du calendrier.

## Plusieurs calendriers

Autant de calendriers que voulu, chacun avec **ses propres** types de rendez-vous, lieux, horaires, règles (délai, horizon, maximum par jour…), e-mails (nom affiché, destinataire des demandes, page de réservation) et agenda Google.

```
[alx_booking id="2"]   le calendrier n°2 (identifiant visible dans Rendez-vous › Calendriers)
[alx_booking]          le calendrier par défaut (le plus ancien)
```

- Plusieurs calendriers peuvent cohabiter sur la même page.
- **Même agenda Google = créneaux partagés** : deux calendriers branchés sur le même agenda (ex. « Consultations » et « Ateliers » d'une même personne) ne peuvent pas être réservés au même moment.
- La clé du compte de service Google est **commune** : la partager avec chaque agenda utilisé suffit.
- Un identifiant n'est jamais réutilisé. Un shortcode d'un calendrier supprimé n'affiche rien aux visiteurs (un avertissement aux rédacteurs connectés).
- Suppression impossible tant que le calendrier a des rendez-vous à venir, ou s'il est le dernier.
- Mise à jour depuis la 0.1 : les réglages existants deviennent le calendrier n°1, les anciens rendez-vous lui sont rattachés ; `[alx_booking]` sans id continue d'afficher ce calendrier.

### Connexion Google Agenda (15 min, une fois)

1. [console.cloud.google.com](https://console.cloud.google.com) › nouveau projet (ex. « site-charlene »).
2. *API et services › Bibliothèque* › activer **Google Calendar API**.
3. *IAM › Comptes de service* › créer un compte › onglet *Clés* › *Ajouter une clé › JSON* → un fichier est téléchargé.
4. Dans **Google Agenda de Charlène** › Paramètres de son agenda › *Partager avec des personnes spécifiques* › ajouter l'adresse `…@….iam.gserviceaccount.com` avec le droit **« Apporter des modifications aux événements »**.
5. Clé JSON — de préférence hors du dossier public :
   ```php
   // wp-config.php
   define( 'ALX_BOOKING_GOOGLE_CREDENTIALS', '/home/u123456/private/google-booking.json' );
   ```
   (ou la coller dans **Rendez-vous › Calendriers**, section « Connexion Google »).
6. Dans chaque calendrier, identifiant de l'agenda : l'adresse Gmail de Charlène pour son agenda principal.
7. **Tester la connexion à Google Agenda** depuis la fiche du calendrier.

Tant qu'un calendrier n'est pas relié, les réservations fonctionnent mais **rien n'arrive dans l'agenda** : un avertissement l'indique dans l'administration. Les rendez-vous pris avant la connexion sont ajoutés à l'agenda quand on les accepte, ou avec le bouton « Ajouter à Google Agenda » de leur fiche.

Pourquoi un compte de service plutôt qu'OAuth : pas d'écran de consentement à faire valider par Google, pas de jeton qui expire si Charlène change son mot de passe. Limite : un compte de service ne peut pas *inviter* le client à l'événement (il faudrait Google Workspace) — le client reçoit un .ics à la place, et ses coordonnées sont dans la description de l'événement.

## Sécurité et robustesse

| Risque | Parade |
|---|---|
| Double réservation simultanée | Verrou atomique par jour + revérification Google sans cache avant d'enregistrer ; calendriers sur le même agenda Google bloqués entre eux |
| Google indisponible | Calendrier fermé avec message (jamais de créneau proposé « à l'aveugle ») ; une demande n'est jamais enregistrée sans son événement Google |
| Antivirus de messagerie qui « clique » les liens | Les liens Accepter/Refuser affichent une page de confirmation ; l'action se fait au clic (POST) |
| Lien falsifié | Signature HMAC (id + action + jeton aléatoire du RDV + sel WordPress) |
| Robots | Champ piège + temps minimal de saisie + 5 demandes/h/IP |
| Cache de page (LiteSpeed chez Hostinger) | Pas de nonce dans la page : le bloc reste compatible avec le cache ; l'API répond `no-store` |
| Clé Google | Stockable hors webroot via constante ; option non autoloadée ; supprimée à la désinstallation |

## Points d'extension

```php
add_filter( 'alxb_external_busy', fn( $busy, $from, $to, $calendar ) => $busy, 10, 4 );   // ajouter des indispos ($calendar = réglages du calendrier)
add_filter( 'alxb_month_slots', fn( $days, $type, $lieu, $month, $calendar_id ) => $days, 10, 5 );
add_filter( 'alxb_email_client_confirmed', fn( $mail, $booking ) => $mail, 10, 2 ); // sujet + html
add_action( 'alxb_booking_created', fn( $booking ) => null );
add_action( 'alxb_status_changed', fn( $booking, $status ) => null, 10, 2 );
```

Styles : toutes les couleurs et polices sont des variables CSS (`--alxb-primary`, `--alxb-accent`, `--alxb-font-title`…) à surcharger dans le thème pour un autre client.

## Tests réalisés

Sur un WordPress 7.2 de test, avec un faux serveur Google qui vérifie réellement la signature JWT :
calcul des créneaux (horaires, week-end, délai, trajets, plafond quotidien), erreurs de configuration
(mauvais agenda, mauvaise clé), création / confirmation / refus / annulation synchronisés avec l'agenda,
double réservation (409), champ piège, liens signés (GET sans effet, signature falsifiée 403, re-POST 409),
e-mails et .ics, parcours complet dans Chrome (desktop + mobile), écrans d'administration.
