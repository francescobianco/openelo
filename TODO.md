# TODO

- Introdurre lo stile di circuito, nel circuito si potra camviare lo stile questo camviere come si genera la classifica e altri comportamenti particolari

leggere queste email per le ipotesi di stili di circuito:
 la ladder proposta da Richard Hendin
 il knockout proposto da James chesswhitstable@gmail.com
---

# TODO — Piattaforma tornei (missione attuale, dicembre 2026)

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
