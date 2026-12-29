const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

function calendar() {
  const script = fs.readFileSync('public/app.js', 'utf8');
  const context = vm.createContext({ AbortController });
  vm.runInContext(script.replace(/init\(\);\s*$/, ''), context);
  return code => vm.runInContext(code, context, { timeout: 1000 });
}

test('Gleiche lange Platznamen behalten einen eindeutigen Zusatz', () => {
  const run = calendar();
  const names = run("computeVenueShortNames(['A','B','C'].map(id => ({ id, name: 'Sportplatz am sehr langen gemeinsamen Straßennamen, ' + id })))");
  assert.equal(new Set(names.values()).size, 3);
  for (const name of names.values()) assert.ok(name.length <= 32);
});

test('Die ausgewählte Woche kann zwei Monate umfassen', () => {
  const run = calendar();
  run("showPeriod = () => {}; goToDate('2026-12-05')");
  assert.equal(run('getDefaultDateRange().dateFrom'), '2026-11-01');
  assert.equal(run('formatInputDate(visibleRange().start)'), '2026-11-30');
  run("state.view = 'month'");
  assert.equal(run('formatInputDate(visibleRange().start)'), '2026-12-01');
  assert.equal(run('formatInputDate(visibleRange().end)'), '2026-12-31');
});

test('Letzter abgewählter Platz bleibt abgewählt', () => {
  const run = calendar();
  run("saveVenuesCookie = renderCurrentView = () => {}; state.venues = [{ id: 'A' }]");
  run('applyVenueSelection([]); reconcileVenueSelection()');
  assert.equal(run("isVenueSelected('A')"), false);
  run("applyVenueSelection(['A'])");
  assert.equal(run("isVenueSelected('A')"), true);
});

test('Späte Abrufe und Teilausfälle überschreiben keinen vollständigen Cache', async () => {
  const run = calendar();
  run(`
    let finish, saves = 0;
    const elements = {};
    document = { getElementById: id => elements[id] ||= {} };
    setTeamOverviewLoading = showError = showLoading = showEl = renderCurrentView =
      renderTeamOverview = hideSGSuggestion = detectAndSuggestSGPartners = () => {};
    saveSession = () => saves++;
    state.club = {id: 'A'};
    fetchGamesForClub = () => new Promise(resolve => finish = resolve);
  `);
  const stale = run('fetchGames()');
  await run(`
    state.club = {id: 'B'};
    state.additionalClubs = [{id: 'C'}];
    fetchGamesForClub = async club => {
      if (club.id === 'C') throw new Error();
      return [{startDate:'2026-12-05T12:00:00', homeTeam:'B', venueId:'V'}];
    };
    fetchGames();
  `);
  run('finish([])');
  await stale;
  assert.equal(run('state.games[0].homeTeam'), 'B');
  assert.match(run("elements['games-error-text'].textContent"), /C/);
  assert.equal(run('saves'), 0);
  assert.equal(run('state.loadedFrom'), '');
});

test('Training gehört zur Vereins-ID und bleibt von der Platzbelegung getrennt', () => {
  const run = calendar();
  run(`
    const summary = {}, list = {};
    let visible;
    document = { getElementById: () => ({ querySelector: s => s === 'summary' ? summary : list }) };
    showEl = (_, show) => visible = show;
    trainingSnapshot = { config: {club_id:'A', club_name:'SKV'}, training_sessions: [
      {clubName:'SKV', teamName:'Junioren', weekday:2, startTime:'17:00', endTime:'18:00', sourceUrl:'javascript:void(0)'},
      {clubName:'SGV', teamName:'Andere'}
    ]};
    state.club = {id:'B', name:'SKV'};
    renderTraining();
  `);
  assert.equal(run('visible'), false);
  run("state.additionalClubs = [{id:'A'}]; renderTraining()");
  assert.equal(run('visible'), true);
  assert.match(run('list.innerHTML'), /Mi.*17:00–18:00.*Junioren/);
  assert.doesNotMatch(run('list.innerHTML'), /javascript|Andere/);
});
