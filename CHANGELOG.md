# Registro delle modifiche

## 0.2.1
- La pagina passa sotto il menu **LU3G** di LU3G Hub (*LU3G → MailUp*), come LU3G Transfer; senza Hub ha una voce propria "LU3G MailUp". Il vecchio indirizzo in Impostazioni porta alla nuova pagina.
- Stessa grafica degli altri plugin LU3G: intestazione scura con logo e riepilogo (stato dell'account, liste e gruppi, iscrizioni non arrivate), schede Impostazioni e Registro invii, card numerate, campi e pulsanti LU3G, barra di salvataggio, font Manrope incluso nel plugin (`assets/`).
- Registro: esiti come etichette colorate, filtri a pillola, colonne a larghezza fissa. Esiti più brevi: "Senza consenso" e "Da riprovare".
- Gli avvisi di Elementor Pro e degli invii falliti, nella pagina del plugin, stanno dentro la grafica LU3G invece che in cima alla bacheca.

## 0.2.0
- **Registro invii** (nuova scheda in *Impostazioni → LU3G MailUp*): ogni invio di un form con l'azione MailUp, con data, form e pagina, email mascherata (`ma***@dominio.it`), lista e gruppo, esito e dettagli. Filtro per esito e 50 righe per pagina.
- Esiti: iscritto, in attesa di conferma (double opt-in), saltato senza consenso, nuovo tentativo programmato, fallito.
- **Nuovi tentativi automatici**: se MailUp non risponde o dà un errore passeggero (rete, 5xx, 429, anche al login) si riprova dopo 5 minuti, 30 minuti e 2 ore con il cron di WordPress. Gli errori che non si risolvono da soli (credenziali, lista inesistente, dati rifiutati) diventano subito "falliti". Il form non aspetta mai i nuovi tentativi.
- Pulsante **Riprova** sugli invii falliti, per 7 giorni.
- **Avviso in bacheca** con il numero di iscrizioni non arrivate a MailUp dall'ultima volta che si è aperto il registro.
- Privacy: i dati completi del contatto si salvano solo per i nuovi tentativi, cifrati, e si cancellano appena l'invio è chiuso (subito se riesce, dopo 7 giorni se fallisce). Le righe del registro si cancellano dopo 90 giorni.
- Tabella `{prefix}lu3g_mailup_log` creata all'attivazione o al primo caricamento dopo l'aggiornamento; la disinstallazione la cancella insieme alle operazioni programmate.

## 0.1.0
- Prima versione.
- *Impostazioni → LU3G MailUp*: Client ID, Client Secret, utente e password dell'account MailUp del cliente, con **Salva e prova connessione**. Client Secret, password e token sono cifrati con le chiavi di `wp-config.php`.
- La prova legge liste e campi del contatto dall'API REST di MailUp; poi la pagina legge i gruppi una lista alla volta, con l'avanzamento a schermo, così anche con molte liste nessuna richiesta supera il limite di tempo del server. **Aggiorna liste** rilegge tutto, **Scollega account** cancella tutto dal sito. L'esito dell'ultima prova resta visibile nella pagina.
- Nuova azione **MailUp** nei form di Elementor Pro: lista, gruppo (facoltativo, il menu mostra solo i gruppi della lista scelta), double opt-in, ID del campo email, ID del campo nome, altri campi MailUp mappati sugli ID dei campi del form, **Iscrivi solo con consenso** con l'ID del campo consenso.
- Senza consenso il contatto non va a MailUp. Un errore di MailUp non blocca il form: si salva come ultimo errore nella pagina delle impostazioni e Elementor lo mostra sotto il form solo agli amministratori collegati.
- Esportando un form, lista, gruppo e mappatura non vengono copiati, perché valgono solo per l'account di questo sito.
- Aggiornamenti dal modello comune [lu3g-updater](https://github.com/lu3gofficial/lu3g-updater) (1.0.0) e release da tag `v*` o da *Actions → Release → Run workflow*.
