# TODO

- Introdurre lo stile di circuito, nel circuito si potra camviare lo stile questo camviere come si genera la classifica e altri comportamenti particolari

leggere queste email per le ipotesi di stili di circuito:
 la ladder proposta da Richard Hendin
 il knockout proposto da James chesswhitstable@gmail.com
---

# TODO — Tornei asincroni a partecipazione dinamica (missione attuale, 29/12/2026)

Fatto: sistema `dynamic` (abbinamento tra vicini, triangolo al posto del bye,
classifica sui migliori N risultati, indisponibilità per turno, iscrizioni a
torneo in corso dal turno successivo, riorganizzazione del turno avviato).

- [x] API JSON con chiavi personali (mostrate una volta) e interruttore per utente
- [x] Amministratori del torneo (invito via email, tutto tranne eliminare e nominare)
- [ ] Trasferire la proprietà del torneo a un amministratore
- [x] Spareggi del formato dinamico: Buchholz e progressive score sulle partite del BEST
- [ ] Regole di dettaglio sui colori (es. evitare tre volte lo stesso colore)
- [ ] Durata della stagione / numero massimo di turni (oggi aperto)
- [ ] Decidere se i forfait contano tra i migliori N ("nessun punto senza giocare")
- [ ] Indisponibilità dichiarata dal giocatore stesso (oggi la segna l'organizzatore)
- [ ] Turno "mensile" come mese di calendario invece di 30 giorni?

---

# TODO — Piattaforma tornei (inizio dicembre 2026)

Fatto: tornei (svizzero / girone), iscrizione giocatori (singola, elenco
incollato, import da classe), lancio turni con scadenza, risultati e link
partita, annulla ultimo turno, concludi/riapri, classifica con spareggi,
pagine pubbliche (`?page=explore`, `?page=tournament&id=N`).

- [ ] Esportazione TRF + motore esterno JaVaFo / bbpPairings (verificare licenza JaVaFo)
- [ ] (futuro, non ora: per adesso i risultati li carica solo il creatore del torneo) Risultati inseriti dai giocatori, con conferma dell'avversario
- [ ] Email: abbinamento del turno, promemoria scadenza
- [ ] Iscrizione online dalla pagina pubblica
- [ ] Spareggio Buchholz con correzione FIDE per i forfait / partite non giocate
- [ ] Riposo con valore configurabile (1 / ½ / 0)
- [ ] Riscrivere "Chi Siamo" (`src/pages/about.php`) sulla missione tornei
- [ ] Rinominare a livello di codice "instructor" → "organizer" (oggi solo nei testi)

---

# TODO — Piattaforma corsi e scuole di scacchi (LEGACY, agosto 2026)

Missione attuale (vedi `DESIGN.md`): piattaforma per istruttori di scacchi
indipendenti e scuole di scacchi. Fatto finora: registrazione istruttore,
login/logout, verifica email, reset password, dashboard, classi, studenti,
iscrizioni.

Da definire / prossimi passi:

- [ ] Lezioni e calendario del corso
- [ ] Registro presenze
- [ ] Pagamenti e quote di iscrizione
- [ ] Materiale didattico ed esercizi assegnati
- [ ] Progressi e valutazioni per studente
- [ ] Comunicazioni ai genitori (email già predisposta: `sendStudentClassInvite`)
- [ ] Tornei interni alla scuola, agganciati al motore Elo legacy
- [ ] Riscrivere la pagina "Chi Siamo" (`src/pages/about.php`) sulla nuova missione:
      per ora è scollegata dal menu principale perché racconta ancora il sistema di rating
- [ ] Scuole con più istruttori (ruoli, permessi)
- [ ] Riattivare il multilingua quando andremo oltre l'Italia (`FORCE_LANG=''`)
