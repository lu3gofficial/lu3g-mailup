# Registro delle modifiche

## 0.1.0
- Prima versione.
- *Impostazioni → LU3G MailUp*: Client ID, Client Secret, utente e password dell'account MailUp del cliente, con **Salva e prova connessione**. Client Secret, password e token sono cifrati con le chiavi di `wp-config.php`.
- La prova legge liste e campi del contatto dall'API REST di MailUp; poi la pagina legge i gruppi una lista alla volta, con l'avanzamento a schermo, così anche con molte liste nessuna richiesta supera il limite di tempo del server. **Aggiorna liste** rilegge tutto, **Scollega account** cancella tutto dal sito. L'esito dell'ultima prova resta visibile nella pagina.
- Nuova azione **MailUp** nei form di Elementor Pro: lista, gruppo (facoltativo, il menu mostra solo i gruppi della lista scelta), double opt-in, ID del campo email, ID del campo nome, altri campi MailUp mappati sugli ID dei campi del form, **Iscrivi solo con consenso** con l'ID del campo consenso.
- Senza consenso il contatto non va a MailUp. Un errore di MailUp non blocca il form: si salva come ultimo errore nella pagina delle impostazioni e Elementor lo mostra sotto il form solo agli amministratori collegati.
- Esportando un form, lista, gruppo e mappatura non vengono copiati, perché valgono solo per l'account di questo sito.
- Aggiornamenti dal modello comune [lu3g-updater](https://github.com/lu3gofficial/lu3g-updater) (1.0.0) e release da tag `v*` o da *Actions → Release → Run workflow*.
