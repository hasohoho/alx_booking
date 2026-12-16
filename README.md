# alx-booking

Widget de prise de rendez-vous à intégrer sur les sites clients. **Un fichier JSON par client** suffit pour adapter le style, les textes, les prestations et les disponibilités.

Aucune dépendance et aucun build : un seul fichier `src/alx-booking.js` (Web Component avec Shadow DOM, donc le CSS du site hôte ne le casse pas).

## Intégration

```html
<script type="module" src="/alx-booking/src/alx-booking.js"></script>
<alx-booking client="alxcomm"></alx-booking>
```

- `client="alxcomm"` charge `clients/alxcomm.json`.
- `src="/chemin/vers/config.json"` charge n'importe quel fichier.
- En JS : `document.querySelector('alx-booking').config = { ... }`.

Démo locale avec le sélecteur de clients :

```bash
python3 -m http.server 8000
```

puis http://localhost:8000.

## Ajouter un client

1. Copier `clients/alxcomm.json` vers `clients/<client>.json`.
2. Modifier le bloc `theme` (couleurs, polices, arrondis, ombre).
3. Adapter `services`, `places`, `availability` et `texts`.

### `theme`, les variables de style

Chaque clé devient une variable CSS `--ab-<clé>` (ex. `accentSoft` → `--ab-accent-soft`).

| Clé | Rôle |
| --- | --- |
| `font`, `headingFont` | Polices du texte et des titres. La police doit être chargée par le site hôte, ou déclarée dans `fonts`. |
| `ink`, `muted`, `faint` | Texte principal, secondaire, jours indisponibles. |
| `surface`, `line`, `fieldLine` | Fond des colonnes, séparateurs, bordure des champs. |
| `accent`, `accentInk`, `accentSoft`, `onAccent`, `accentDisabled` | Couleur de marque : sélection, texte des jours libres, fond des jours libres, texte sur l'accent, bouton désactivé. |
| `focusRing` | Halo autour du champ actif. |
| `radius`, `optionRadius`, `fieldRadius`, `pillRadius`, `dayRadius` | Arrondis : carte, prestations, champs et créneaux, boutons « lieu » et envoi, jours. |
| `shadow`, `padding` | Ombre de la carte, marge intérieure des colonnes. |
| `labelTracking`, `labelTransform` | Style des titres d'étape (`uppercase` / `none`). |

Pour aller plus loin :

- `"css": "h3{font-style:italic}"` : CSS libre injecté dans le widget.
- Depuis la page hôte : `alx-booking { --ab-accent: #e63946 }` ou `alx-booking::part(submit) { … }`. Parts disponibles : `card`, `column`, `option`, `pill`, `day`, `slot`, `label`, `field`, `submit`, `done`.
- `"fonts": [{ "family": "Ma Police", "src": "../fonts/ma-police.woff2", "weight": "400" }]` ou `[{ "href": "https://fonts.googleapis.com/css2?…" }]`.

### Contenu et règles

```jsonc
"services": [{ "id": "audit", "label": "Audit gratuit", "detail": "30 min · …", "duration": 30, "slots": ["09:00"] /* optionnel */ }],
"places":   [{ "id": "visio", "label": "Visio" }],          // [] pour masquer « Le lieu »
"availability": {
  "weekdays": [1,2,3,4,5],                                  // 0 = dimanche
  "minDelayDays": 2, "horizonMonths": 3,
  "slots": ["09:00","10:30","14:00"],
  "slotsByWeekday": { "6": ["09:00","11:00"] },             // samedi matin seulement
  "closed": ["2026-12-24", "2026-12-26/2027-01-02"],        // jours ou plages fermés
  "busy": { "2026-12-18": ["10:30"] }                       // créneaux déjà pris
},
"fields": { "phone": true, "message": false },
"texts": { "submit": "Envoyer la demande", … },             // toute clé de DEFAULT_TEXTS
"privacyUrl": "politique-de-confidentialite.html",
"endpoint": "https://…/api/booking"                         // POST JSON ; null = mode démo
```

## Événements

- `alx-booking:submit` est émis avant l'envoi, avec la réservation dans `detail`. Un `preventDefault()` permet à la page de gérer l'envoi elle-même.
- `alx-booking:sent` est émis une fois l'envoi réussi.

## Note ALXCOMM

Le thème `alxcomm` reprend la maquette de `sitealx.alxcomm.fr/#rdv` : violet `#6043EF`, Averta CY, carte arrondie à 28 px. Les fichiers Averta CY ne sont pas inclus, car cette police est sous licence. Le site ALXCOMM les déclare déjà dans `site.css`, et ailleurs le widget se rabat sur Outfit.
