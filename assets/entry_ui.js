/*
 * Gemeinsames Verhalten der drei Erfassungsfenster (Mitarbeit,
 * Lernrückmeldung, Kompetenz), siehe lib/entry_ui.php:
 *  - "Mehrere": Einzel- oder Mehrfachauswahl
 *  - Liste | Sitzplan
 *  - Eintrag am Smartphone als Fenster von unten, Leiste "Erfassen" bei
 *    Mehrfachauswahl
 *  - Bestätigung als kurze Einblendung oben
 * Die Auswahl selbst verwaltet jede Seite; sie meldet Änderungen über
 * EntryUI.changed(addedId) und liefert die Anzahl über opts.count().
 */
(function(){
  var mq = window.matchMedia('(max-width: 899px)');
  var opts = {};
  var api = { multi: false };
  var $ = function(id){ return document.getElementById(id); };

  api.isMobile = function(){ return mq.matches; };

  /** Einzelauswahl: id ersetzt die Auswahl (nochmals tippen hebt sie auf). Mehrfach: umschalten. */
  api.pick = function(set, id){
    id = String(id);
    if(api.multi){
      if(set.has(id)) set.delete(id); else set.add(id);
      return set.has(id) ? id : '';
    }
    var only = set.size === 1 && set.has(id);
    set.clear();
    if(!only) set.add(id);
    return only ? '' : id;
  };

  api.open = function(){
    if(!api.isMobile()) return;
    var e = $('pnEntry'); if(!e) return;
    e.classList.add('is-open');
    var b = $('pnBackdrop'); if(b) b.hidden = false;
    document.documentElement.classList.add('pn-noscroll');
    api.refresh();
  };
  api.close = function(cancel){
    var e = $('pnEntry'); if(e) e.classList.remove('is-open');
    var b = $('pnBackdrop'); if(b) b.hidden = true;
    document.documentElement.classList.remove('pn-noscroll');
    if(cancel && !api.multi && api.isMobile() && opts.clear) opts.clear();
    api.refresh();
  };
  api.isOpen = function(){ var e = $('pnEntry'); return !!(e && e.classList.contains('is-open')); };

  api.refresh = function(){
    var n = opts.count ? opts.count() : 0;
    var bar = $('pnMobileBar');
    if(bar) bar.hidden = !api.isMobile() || n === 0 || api.isOpen();
    var t = $('pnMobileBarText');
    if(t) t.textContent = n === 1 ? '1 Person ausgewählt' : n + ' Personen ausgewählt';
    var go = $('pnMobileBarGo');
    if(go) go.textContent = n > 1 ? 'Für ' + n + ' erfassen' : 'Erfassen';
  };

  /** Nach jeder Änderung der Auswahl aufrufen. */
  api.changed = function(addedId, bulk){
    if(api.isMobile() && !api.multi && !bulk && addedId) api.open();
    if(api.isMobile() && api.isOpen() && opts.count && opts.count() === 0) api.close(false);
    api.refresh();
  };

  api.setMulti = function(on){
    api.multi = !!on;
    var b = $('pnMultiToggle');
    if(b) b.setAttribute('aria-pressed', api.multi ? 'true' : 'false');
    var hint = $('pnPickHint');
    if(hint) hint.textContent = api.multi ? 'Alle antippen, die denselben Eintrag bekommen' : 'Person antippen';
    if(opts.onMulti) opts.onMulti(api.multi);
    api.refresh();
  };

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
    var mb = $('pnMultiToggle');
    if(mb) mb.addEventListener('click', function(){ api.setMulti(!api.multi); });
    document.querySelectorAll('[data-entry-view]').forEach(function(b){
      b.addEventListener('click', function(){ api.setView(b.getAttribute('data-entry-view')); });
    });
    var c = $('pnSheetClose'); if(c) c.addEventListener('click', function(){ api.close(true); });
    var bd = $('pnBackdrop'); if(bd) bd.addEventListener('click', function(){ api.close(true); });
    var go = $('pnMobileBarGo'); if(go) go.addEventListener('click', api.open);
    document.addEventListener('keydown', function(e){ if(e.key === 'Escape' && api.isOpen()) api.close(false); });
    // Aufgeklappte Abschnitte (z. B. „Details“) im Erfassungsfeld sichtbar
    // machen: Sonst öffnen sie sich unterhalb der Speicherleiste und man
    // müsste erst scrollen. Gescrollt wird nur so weit wie nötig, höchstens
    // bis die Überschrift des Abschnitts oben steht.
    document.addEventListener('toggle', function(e){
      var d = e.target;
      if(!d || d.tagName !== 'DETAILS' || !d.open) return;
      var body = d.closest('.pn-entry-body'); if(!body) return;
      var sum = d.querySelector('summary') || d;
      var br = body.getBoundingClientRect(), dr = d.getBoundingClientRect(), sr = sum.getBoundingClientRect();
      var need = dr.bottom - br.bottom + 8;
      if(need <= 0) return;
      var by = Math.min(need, sr.top - br.top - 8);
      if(by > 0) body.scrollBy({ top: by, behavior: 'smooth' });
    }, true);
    var onMq = function(){ if(!api.isMobile()) api.close(false); api.refresh(); };
    if(mq.addEventListener) mq.addEventListener('change', onMq); else if(mq.addListener) mq.addListener(onMq);
    var msg = document.querySelector('[data-entry-toast]');
    if(msg && msg.getAttribute('data-entry-toast')) api.toast(msg.getAttribute('data-entry-toast'));
    api.refresh();
  };

  window.EntryUI = api;
})();
