# LU3G MailUp

Plugin WordPress che collega i form di **Elementor Pro** a **MailUp**. Aggiunge l'azione "MailUp" in *Azioni dopo
l'invio*: il contatto viene iscritto a una lista e a un gruppo dell'account MailUp del cliente, solo se ha dato il
consenso marketing.

Fa parte dei plugin LU3G gestiti da [LU3G Hub](https://github.com/lu3gofficial/lu3g-hub) (proprietà
`Plugin_Wordpress = yes`).

## Come si usa
1. Nella console MailUp del cliente: *Impostazioni → Impostazioni account → Developer's corner → API Keys*, crea una
   chiave e copia **Client ID** e **Client Secret**. Meglio creare anche un utente MailUp dedicato all'API.
2. Sul sito: *LU3G → MailUp* (menu di LU3G Hub; senza Hub, voce *LU3G MailUp*), inserisci Client ID, Client Secret, utente e password e premi
   **Salva e prova connessione**. Compaiono liste e gruppi dell'account.
3. In un form Elementor: *Azioni dopo l'invio* → aggiungi **MailUp**. Nel pannello MailUp scegli lista e gruppo,
   scrivi l'ID del campo email (scheda *Avanzate* del campo) e l'ID della casella del consenso marketing.

| Impostazione | Cosa fa |
| --- | --- |
| Lista | Lista MailUp in cui iscrivere il contatto |
| Gruppo | Facoltativo: il menu mostra solo i gruppi della lista scelta |
| Double opt-in | MailUp manda l'email di conferma; il contatto resta "in attesa" finché non conferma |
| ID campo email | Obbligatorio, di solito `email` |
| ID campo nome contatto | Facoltativo, va nel nome del contatto |
| Altri campi | Campo MailUp → ID del campo del form |
| Iscrivi solo con consenso + ID campo consenso | Se la casella non è spuntata il contatto non va a MailUp |

Un errore di MailUp non blocca mai il form. Gli errori passeggeri si riprovano da soli dopo 5 minuti, 30 minuti e 2
ore; tutto finisce nella scheda **Registro invii**, con il pulsante Riprova sui falliti e un avviso in bacheca. Agli
amministratori collegati l'errore compare anche sotto il form.

Il cron di WordPress parte solo con le visite: sui siti con poco traffico conviene un cron vero dal server
(`define( 'DISABLE_WP_CRON', true );` e `wp cron event run --due-now` ogni 5 minuti, su Plesk in *Operazioni pianificate*).

## Com'è fatto
```
lu3g-mailup.php               bootstrap, registrazione dell'azione, updater
includes/class-settings.php   credenziali (cifrate), token, liste/gruppi/campi, ultimo errore
includes/class-api.php        API REST MailUp: token OAuth 2 (flusso password), elenchi, iscrizione
includes/class-subscriber.php dalle impostazioni dell'azione e dai valori del form al contatto (consenso, email, campi)
includes/class-form-action.php azione Elementor Pro (pannello e invio)
includes/class-log.php        registro invii (tabella {prefix}lu3g_mailup_log)
includes/class-queue.php      invio con nuovi tentativi (cron lu3g_mu_retry) e pulizia giornaliera (lu3g_mu_cleanup)
includes/class-admin.php      pagina LU3G → MailUp (Impostazioni e Registro invii), avvisi
assets/                       grafica LU3G: admin.css (prefisso lm-), Manrope, logo
includes/class-updater.php    GENERATO da lu3g-updater: non modificare a mano
uninstall.php                 cancella le opzioni del plugin
```

Chiamate MailUp usate (base `https://services.mailup.com/API/v1.1/Rest/ConsoleService.svc`):
`GET /Console/User/Lists`, `GET /Console/List/{id}/Groups`, `GET /Console/Recipient/DynamicFields`,
`POST /Console/List/{id}/Recipient` e `POST /Console/Group/{id}/Recipient` con `ConfirmEmail=true|false`.
Token: `POST https://services.mailup.com/Authorization/OAuth/Token`.

Nessuna credenziale nel codice: il repository è pubblico.

## Rilascio
Come gli altri plugin LU3G: aumenta `Version` in `lu3g-mailup.php` (e la costante `LU3G_MU_VERSION`), `Stable tag` in
`readme.txt`, aggiungi la voce in `CHANGELOG.md`, poi tag `vX.Y.Z` oppure *Actions → Release → Run workflow* su `main`.
L'updater si rigenera con `sh ../lu3g-updater/bin/sync.sh .`.
