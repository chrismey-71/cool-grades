/*
 * Gemeinsames Verhalten der drei Erfassungsfenster (Mitarbeit,
 * Lernrückmeldung, Kompetenz), siehe lib/entry_ui.php:
 *  - Auswahl sammeln: jeder Tipp nimmt eine Person dazu oder wieder heraus
 *    (meist bekommen mehrere denselben Eintrag). Doppelklick auf einen Platz
 *    erfasst sofort nur diese Person.
 *  - Leiste unten „Für N erfassen“ öffnet das Eingabefenster.
 *  - Eingabefenster: am Smartphone von unten, am Desktop von rechts über den
 *    Sitzplan (breiter als die frühere Spalte daneben).
 *  - Liste | Sitzplan, Bestätigung als kurze Einblendung oben.
 * Die Auswahl selbst verwaltet jede Seite; sie meldet Änderungen über
 * EntryUI.changed() und liefert Anzahl und Namen über opts.count()/opts.names().
 */
(function(){
  var mq = window.matchMedia('(max-width: 899px)');
  var opts = {};
  // Mehrfachauswahl ist immer aktiv; "multi" bleibt für ältere Aufrufer lesbar.
  var api = { multi: true };
  var $ = function(id){ return document.getElementById(id); };
  var lastFocus = null;

  api.isMobile = function(){ return mq.matches; };

  /** Schaltet eine Person in der Auswahl um. Rückgabe: id, wenn hinzugefügt, sonst ''. */
  api.pick = function(set, id){
    id = String(id);
    if(set.has(id)) set.delete(id); else set.add(id);
    return set.has(id) ? id : '';
  };

  api.open = function(){
    var e = $('pnEntry'); if(!e) return;
    if(!e.classList.contains('is-open')) lastFocus = document.activeElement;
    e.classList.add('is-open');
    e.setAttribute('aria-modal', 'true');
    e.setAttribute('role', 'dialog');
    var b = $('pnBackdrop'); if(b) b.hidden = false;
    document.documentElement.classList.add('pn-noscroll');
    api.refresh();
    var focusEl = e.querySelector('.pn-entry-body');
    if(focusEl){ focusEl.scrollTop = 0; }
    var close = $('pnSheetClose');
    setTimeout(function(){ if(close && api.isOpen()) close.focus({ preventScroll: true }); }, 30);
  };
  api.close = function(){
    var e = $('pnEntry'); if(e){ e.classList.remove('is-open'); e.removeAttribute('aria-modal'); }
    var b = $('pnBackdrop'); if(b) b.hidden = true;
    document.documentElement.classList.remove('pn-noscroll');
    api.refresh();
    if(lastFocus && lastFocus.focus && document.contains(lastFocus)) lastFocus.focus({ preventScroll: true });
    lastFocus = null;
  };
  api.isOpen = function(){ var e = $('pnEntry'); return !!(e && e.classList.contains('is-open')); };

  api.refresh = function(){
    var n = opts.count ? opts.count() : 0;
    var bar = $('pnMobileBar');
    if(bar) bar.hidden = n === 0 || api.isOpen();
    var t = $('pnMobileBarText');
    if(t){
      var names = opts.names ? (opts.names() || []) : [];
      var head = n === 1 ? '1 Person' : n + ' Personen';
      t.textContent = '';
      var b = document.createElement('b'); b.textContent = head; t.appendChild(b);
      if(names.length && n <= 3){
        var s = document.createElement('span'); s.className = 'pn-mobilebar-names'; s.textContent = names.join(' · ');
        t.appendChild(s);
      }
    }
    var go = $('pnMobileBarGo');
    if(go) go.textContent = n > 1 ? 'Für ' + n + ' erfassen' : 'Erfassen';
  };

  /** Nach jeder Änderung der Auswahl aufrufen. */
  api.changed = function(){
    if(api.isOpen() && opts.count && opts.count() === 0) api.close();
    api.refresh();
  };

  api.setMulti = function(){ /* Mehrfachauswahl ist immer aktiv */ };

  api.setView = function(view){
    var showSeat = view === 'seat';
    var lv = $('studentListView'), sv = $('studentSeatView');
    if(lv) lv.style.display = showSeat ? 'none' : '';
    if(sv) sv.style.display = showSeat ? '' : 'none';
    var lb = $('studentViewListBtn'), sb = $('studentViewSeatBtn');
    if(lb) lb.setAttribute('aria-pressed', showSeat ? 'false' : 'true');
    if(sb) sb.setAttribute('aria-pressed', showSeat ? 'true' : 'false');
    if(opts.onView) opts.onView(view);
  };

  api.toast = function(msg){
    var t = $('entryToast');
    if(!t){
      t = document.createElement('div');
      t.id = 'entryToast'; t.className = 'entry-toast'; t.setAttribute('role', 'status'); t.setAttribute('aria-live', 'polite');
      document.body.appendChild(t);
    }
    t.textContent = msg; t.hidden = false;
    clearTimeout(api._toastTimer);
    api._toastTimer = setTimeout(function(){ t.hidden = true; }, 2800);
  };

  api.init = function(o){
    opts = o || {};
    document.querySelectorAll('[data-entry-view]').forEach(function(b){
      b.addEventListener('click', function(){ api.setView(b.getAttribute('data-entry-view')); });
    });
    var c = $('pnSheetClose'); if(c) c.addEventListener('click', function(){ api.close(); });
    var back = $('pnSheetBack'); if(back) back.addEventListener('click', function(){ api.close(); });
    var bd = $('pnBackdrop'); if(bd) bd.addEventListener('click', function(){ api.close(); });
    var bar = $('pnMobileBar');
    var go = $('pnMobileBarGo'); if(go) go.addEventListener('click', api.open);
    if(bar && opts.clear && !$('pnMobileBarClear')){
      var clr = document.createElement('button');
      clr.type = 'button'; clr.id = 'pnMobileBarClear'; clr.className = 'pn-mobilebar-clear';
      clr.setAttribute('aria-label', 'Auswahl leeren'); clr.title = 'Auswahl leeren'; clr.textContent = '×';
      clr.addEventListener('click', function(){ opts.clear(); api.refresh(); });
      bar.insertBefore(clr, go || null);
    }
    document.addEventListener('keydown', function(e){
      if(e.key === 'Escape' && api.isOpen()){ api.close(); return; }
      // Fokusfalle im geöffneten Fenster (Tastaturbedienung)
      if(e.key === 'Tab' && api.isOpen()){
        var box = $('pnEntry');
        var f = Array.prototype.filter.call(box.querySelectorAll('button,[href],input,select,textarea,summary,[tabindex]:not([tabindex="-1"])'), function(el){
          return !el.disabled && el.offsetParent !== null && el.getAttribute('tabindex') !== '-1';
        });
        if(!f.length) return;
        var first = f[0], last = f[f.length - 1];
        if(e.shiftKey && document.activeElement === first){ e.preventDefault(); last.focus(); }
        else if(!e.shiftKey && document.activeElement === last){ e.preventDefault(); first.focus(); }
      }
    });
    // Doppelklick auf einen Platz: nur diese Person, Fenster gleich öffnen.
    if(opts.only){
      var picker = document.querySelector('.pn-students');
      if(picker) picker.addEventListener('dblclick', function(e){
        var el = e.target.closest('[data-student-id]');
        if(!el) return;
        e.preventDefault();
        if(window.getSelection) try{ window.getSelection().removeAllRanges(); }catch(_){}
        opts.only(String(el.getAttribute('data-student-id')));
        api.open();
      });
    }
    // Aufgeklappte Abschnitte (z. B. „Details“) im Erfassungsfeld sichtbar
    // machen: Sonst öffnen sie sich unterhalb der Speicherleiste und man
    // müsste erst scrollen. Gescrollt wird nur so weit wie nötig, höchstens
    // bis die Überschrift des Abschnitts oben steht.
    document.addEventListener('toggle', function(e){
      var d = e.target;
      if(!d || d.tagName !== 'DETAILS' || !d.open) return;
      // Automatisch geöffnet (z. B. Details nach der Wahl des Anlasses): nicht
      // wegscrollen, sonst verschwindet die eben getroffene Auswahl aus dem Blick.
      if(d._autoOpened){ d._autoOpened = false; return; }
      var body = d.closest('.pn-entry-body'); if(!body) return;
      var sum = d.querySelector('summary') || d;
      var br = body.getBoundingClientRect(), dr = d.getBoundingClientRect(), sr = sum.getBoundingClientRect();
      var need = dr.bottom - br.bottom + 8;
      if(need <= 0) return;
      var by = Math.min(need, sr.top - br.top - 8);
      if(by > 0) body.scrollBy({ top: by, behavior: 'smooth' });
    }, true);
    var hint = $('pnPickHint');
    if(hint) hint.textContent = 'Personen antippen, dann „Erfassen“';
    var msg = document.querySelector('[data-entry-toast]');
    if(msg && msg.getAttribute('data-entry-toast')) api.toast(msg.getAttribute('data-entry-toast'));
    api.refresh();
  };

  window.EntryUI = api;
})();
