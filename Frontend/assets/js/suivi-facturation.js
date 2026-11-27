// Suivi de la facturation (semaine / mois, comparé à la période précédente) : bloc affiché dans le tableau de bord (facturation, direction).
// Usage : SuiviFacturation.monter(element)   — les chiffres viennent de api/factures-suivi.php ; sans droit, le bloc reste vide.
var SuiviFacturation = (function () {
  var periode = 'semaine';
  try { if (localStorage.getItem('suivi-facturation') === 'mois') periode = 'mois'; } catch (e) {}
  function eur(x) { return Number(x || 0).toLocaleString('fr-FR', { maximumFractionDigits: 0 }) + ' €'; }
  function nfs(x) { return String(x).replace('.', ','); }
  function dfr(d) { return d.split('-').reverse().join('/'); }
  // bon = true si une hausse est une bonne chose ; mode 'n' : écart en nombre (factures).
  function dlt(cour, prec, bon, mode) {
    var e = cour - prec, txt;
    if (mode === 'n') { if (!e) return '<small class="delta eq">= stable</small>'; txt = Math.abs(e) + (e > 0 ? ' de plus' : ' de moins'); }
    else { if (!prec) return '<small class="delta">&nbsp;</small>'; var r = Math.round(e * 100 / prec); if (!r) return '<small class="delta eq">= stable vs période préc.</small>'; txt = Math.abs(r) + ' % vs période préc.'; }
    return '<small class="delta ' + ((e > 0) === bon ? 'up' : 'dn') + '">' + (e > 0 ? '▲ ' : '▼ ') + txt + '</small>';
  }
  function carteK(t, lib, val, cmp) { return '<div class="card kpi-i t-' + t + '"><span>' + lib + '</span><b>' + val + '</b>' + cmp + '</div>'; }
  function barre(lib, pct, col, val) { return '<div class="hb"><span>' + lib + '</span><u><i style="width:' + Math.max(0, Math.min(100, pct)) + '%;background:' + col + '"></i></u><em>' + val + '</em></div>'; }
  function anneau(parts, total) {
    var r = 40, c = 2 * Math.PI * r, dec = 0, h = '<svg class="graph" width="160" height="160" viewBox="0 0 100 100" role="img" aria-label="État des factures"><circle cx="50" cy="50" r="' + r + '" fill="none" stroke="#e6ecf1" stroke-width="13"/>';
    for (var i = 0; i < parts.length; i++) {
      if (!total || !parts[i][0]) continue;
      var part = parts[i][0] * 100 / total;
      h += '<circle cx="50" cy="50" r="' + r + '" fill="none" stroke="' + parts[i][1] + '" stroke-width="13" stroke-dasharray="' + Math.max(0, c * part / 100 - (parts.length > 1 ? 1.2 : 0)).toFixed(1) + ' ' + c.toFixed(1) + '" stroke-dashoffset="' + (-c * dec / 100).toFixed(1) + '" transform="rotate(-90 50 50)"/>';
      dec += part;
    }
    return h + '<text x="50" y="49" text-anchor="middle" font-size="16" font-weight="700" fill="#1f2d3a">' + total + '</text><text x="50" y="62" text-anchor="middle" font-size="7" fill="#5a6877">facture' + (total > 1 ? 's' : '') + '</text></svg>';
  }
  function courbe(ev) {
    var W = 300, H = 120, n = ev.libelles.length, G = 22, mx = 1, i, x, y, pts = [[], []], sers = [ev.facture, ev.encaisse];
    for (i = 0; i < n; i++) mx = Math.max(mx, ev.facture[i], ev.encaisse[i]);
    for (var s = 0; s < 2; s++) for (i = 0; i < n; i++) { x = G + i * (W - 2 * G) / Math.max(1, n - 1); y = H - 26 - sers[s][i] / mx * (H - 46); pts[s].push(x.toFixed(0) + ',' + y.toFixed(0)); }
    var lab = ''; for (i = 0; i < n; i += (n > 6 ? 2 : 1)) lab += '<text x="' + (G + i * (W - 2 * G) / Math.max(1, n - 1)).toFixed(0) + '" y="' + (H - 6) + '" text-anchor="middle" font-size="11" fill="#5a6877">' + ev.libelles[i] + '</text>';
    return '<svg class="graph" width="100%" viewBox="0 0 ' + W + ' ' + H + '" role="img" aria-label="Évolution du facturé et de l\'encaissé"><polyline points="' + pts[0].join(' ') + '" fill="none" stroke="#b9770e" stroke-width="2.5"/><polyline points="' + pts[1].join(' ') + '" fill="none" stroke="#1d7a4b" stroke-width="2.5" stroke-dasharray="5 4"/>' + lab + '</svg>' +
      '<div class="legende"><span><b style="background:#b9770e"></b>Facturé</span><span><b style="background:#1d7a4b"></b>Encaissé</span></div>';
  }
  function histo(jours, mois) {
    var max = 0, i, h;
    for (i = 0; i < jours.length; i++) max = Math.max(max, jours[i].actuel, jours[i].precedent || 0);
    if (!max) return '<p class="empty">Aucune facture émise sur cette période ni sur la précédente.</p>';
    h = '<div class="histo cmp' + (mois ? ' dense mois' : '') + '">';
    for (i = 0; i < jours.length; i++) {
      var j = jours[i], lib = (!mois || i === 0 || (i + 1) % 5 === 0) ? j.libelle : '';
      h += '<div class="col"><div class="paire"><i class="a" style="height:' + Math.round((j.precedent || 0) / max * 100) + '%" title="Précédent : ' + eur(j.precedent) + '"></i><i class="r" style="height:' + Math.round(j.actuel / max * 100) + '%" title="' + eur(j.actuel) + '"></i></div><span>' + lib + '</span></div>';
    }
    return h + '</div><div class="legende"><span><b style="background:#1f6f8b"></b>' + (mois ? 'Ce mois' : 'Cette semaine') + '</span><span><b style="background:#bfd9e2"></b>' + (mois ? 'Mois dernier' : 'Semaine dernière') + '</span></div>';
  }
  function monter(zone) {
    appel('factures-suivi.php?periode=' + periode).then(function (r) {
      if (!r.ok) { zone.innerHTML = ''; return; }          // pas de droit sur le suivi : on n'affiche rien
      var d = r.data, a = d.actuel, p = d.precedent, mois = d.periode === 'mois', e = a.etat, tot = e.payees + e.partielles + e.impayees, pm = a.par_mode, mpm = Math.max(1, pm.banque, pm.espece, pm.operateur), tp = a.part_organismes + a.part_beneficiaires || 1;
      zone.innerHTML = '<div class="suivi-barre"><div class="seg" role="group" aria-label="Période"><button type="button" data-p="semaine" aria-pressed="' + (mois ? 'false' : 'true') + '">Semaine</button><button type="button" data-p="mois" aria-pressed="' + (mois ? 'true' : 'false') + '">Mois</button></div>' +
        '<span class="muted">' + (mois ? 'Ce mois' : 'Du ' + dfr(d.du) + ' au ' + dfr(d.au)) + ' · comparé à ' + (mois ? 'le mois dernier' : 'la semaine du ' + dfr(d.du_precedent) + ' au ' + dfr(d.au_precedent)) + '</span></div>' +
        '<section class="kpis n4">' + carteK('brand', 'Facturé ' + (mois ? 'ce mois' : 'cette semaine'), eur(a.facture), dlt(a.facture, p.facture, true)) + carteK('ok', 'Encaissé', eur(a.encaisse), dlt(a.encaisse, p.encaisse, true)) +
        carteK('warn', 'Reste à payer', eur(a.reste), dlt(a.reste, p.reste, false)) + carteK('danger', 'Factures non soldées', a.impayees, dlt(a.impayees, p.impayees, false, 'n')) + '</section>' +
        '<div class="ind-g g21"><section class="card t-brand"><h2>Facturé par jour</h2>' + histo(d.jours, mois) + '</section>' +
        '<section class="card t-ok centre"><h2>État des factures</h2>' + anneau([[e.payees, '#1d7a4b'], [e.partielles, '#b9770e'], [e.impayees, '#b3261e']], tot) +
          '<div class="etat">' + barre('Payées', tot ? e.payees * 100 / tot : 0, '#1d7a4b', e.payees) + barre('Partielles', tot ? e.partielles * 100 / tot : 0, '#b9770e', e.partielles) + barre('Impayées', tot ? e.impayees * 100 / tot : 0, '#b3261e', e.impayees) + '</div></section></div>' +
        '<div class="ind-g g3"><section class="card t-violet"><h2>Encaissé par mode</h2>' + barre('Virement', pm.banque * 100 / mpm, '#6b4fb0', eur(pm.banque)) + barre('Espèces', pm.espece * 100 / mpm, '#6b4fb0', eur(pm.espece)) + barre('Mobile money', pm.operateur * 100 / mpm, '#6b4fb0', eur(pm.operateur)) + '</section>' +
        '<section class="card t-brand"><h2>Qui paie ?</h2>' + barre('Organismes payeurs', a.part_organismes * 100 / tp, '#1f6f8b', eur(a.part_organismes)) + barre('Bénéficiaires', a.part_beneficiaires * 100 / tp, '#4fb3d1', eur(a.part_beneficiaires)) + '<p class="muted">Part de la facturation ' + (mois ? 'du mois' : 'de la semaine') + '.</p></section>' +
        '<section class="card t-warn"><h2>Évolution sur ' + (mois ? '6 mois' : '8 semaines') + '</h2>' + courbe(d.evolution) + '</section></div>';
      var bs = zone.querySelectorAll('.seg button');
      for (var k = 0; k < bs.length; k++) bs[k].addEventListener('click', function () {
        periode = this.getAttribute('data-p'); try { localStorage.setItem('suivi-facturation', periode); } catch (e2) {}
        monter(zone);
      });
    });
  }
  return { monter: monter };
})();
