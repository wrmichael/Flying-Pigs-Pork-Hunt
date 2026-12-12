// Morse Listen unit tests: node tests/morse-test.js
'use strict';
const M = require('../assets/morse.js');
let pass = 0, fail = 0;
function check(name, cond) {
  if (cond) { pass++; console.log('ok - ' + name); }
  else { fail++; console.log('FAIL - ' + name); }
}
check('messageText keys DE call body',
  M.messageText('AC9HP', 'cq oink!') === 'DE AC9HP CQ OINK!');
check('messageText drops unsupported chars',
  M.messageText('W0EB', 'hi ~there~ #fp') === 'DE W0EB HI THERE FP');
check('clampWpm bounds 5-40, default 18',
  M.clampWpm(2) === 5 && M.clampWpm(99) === 40
  && M.clampWpm(0) === 18 && M.clampWpm(18.4) === 18);
// PARIS at 20 wpm: dit=60ms. E = one dit.
let els = M.textToElements('E', 20);
check('E is one 60ms dit at 20wpm',
  els.length === 1 && els[0].on && els[0].ms === 60);
// T = one dah = 180ms.
els = M.textToElements('T', 20);
check('T is one 180ms dah', els.length === 1 && els[0].ms === 180);
// A = dit, 1 gap, dah.
els = M.textToElements('A', 20);
check('A elements dit/gap/dah',
  els.map(e => (e.on ? 1 : 0) + ':' + e.ms).join(',')
    === '1:60,0:60,1:180');
// Letter gap 3, word gap 7.
els = M.textToElements('E E', 20);
check('word gap is 7 dits',
  els.length === 3 && !els[1].on && els[1].ms === 420);
els = M.textToElements('EE', 20);
check('letter gap is 3 dits',
  els.length === 3 && !els[1].on && els[1].ms === 180);
// SOS duration sanity at 18 wpm (dit=66.67): 9 elements on
// (5 dit + ... S=3dit, O=3dah, S=3dit) + gaps.
check('SOS duration positive and scales with speed',
  M.durationMs('SOS', 10) > M.durationMs('SOS', 20)
  && Math.abs(M.durationMs('SOS', 20) - 1620) < 1);
check('empty/unsupported text keys nothing',
  M.textToElements('', 18).length === 0
  && M.textToElements('~~~', 18).length === 0);
// Listen gating: on + fresh + not own.
const msg = {call: 'KB9BVN', body: 'hello'};
check('keys fresh message when listen on',
  M.shouldKey(msg, {listen: true, initial: false, ownCall: 'AC9HP'}));
check('silent when listen off',
  !M.shouldKey(msg, {listen: false, initial: false, ownCall: 'AC9HP'}));
check('backlog never keyed',
  !M.shouldKey(msg, {listen: true, initial: true, ownCall: 'AC9HP'}));
check('own message never keyed',
  !M.shouldKey({call: 'ac9hp', body: 'hi'},
    {listen: true, initial: false, ownCall: 'AC9HP'}));
check('empty body never keyed',
  !M.shouldKey({call: 'KB9BVN', body: ''},
    {listen: true, initial: false, ownCall: 'AC9HP'}));
console.log('\n' + pass + ' passed, ' + fail + ' failed');
process.exit(fail ? 1 : 0);
