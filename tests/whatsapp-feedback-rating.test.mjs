// Regression tests for F-WA-18 (feedback rating parser over-matching).
// Belongs in: tests/whatsapp-feedback-rating.test.mjs
// Run: node --test tests/whatsapp-feedback-rating.test.mjs
// The three rating regexes are EXTRACTED from worker/server.mjs (not duplicated
// here), then exercised against message cases. On baseline fbb0915 the
// over-match cases FAIL (e.g. "I have 2 questions" parses as rating 2).
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const SRC = readFileSync(new URL('../worker/server.mjs', import.meta.url), 'utf8');

// Extract the three rating regexes from the feedback section of the handler.
const sectionStart = SRC.indexOf('let parsedRating = null;');
const sectionEnd = SRC.indexOf('if (parsedRating) {', sectionStart);
assert.ok(sectionStart > 0 && sectionEnd > sectionStart, 'feedback parsing section not found');
const section = SRC.slice(sectionStart, sectionEnd);

function extractRegex(predicate, label) {
  const literals = [...section.matchAll(/\/(?:\\.|[^/\n])+\/[a-z]*/g)].map((m) => m[0]);
  const found = literals.find(predicate);
  assert.ok(found, `rating regex not found: ${label} (literals: ${literals.join(' | ')})`);
  // eslint-disable-next-line no-eval
  return eval(found);
}

const starOnly = extractRegex((s) => s.includes('⭐|★') && s.includes('{1,5}'), 'stars-only');
const numMatch = extractRegex((s) => s.includes('[1-5]') && s.includes('rating'), 'numeric');
const wordMatch = extractRegex((s) => s.includes('one|two|three'), 'word');

// Mirrors the fixed parse order: stars-only, numeric-only, word-only.
function parseRating(rawBody) {
  const trimmed = rawBody.trim();
  if (starOnly.test(trimmed)) return (trimmed.match(/⭐|★/g) || []).length;
  const num = trimmed.match(numMatch);
  if (num) return Number(num[1]);
  const word = trimmed.toLowerCase().match(wordMatch);
  if (word) return { one: 1, two: 2, three: 3, four: 4, five: 5 }[word[1]];
  return null;
}

const cases = [
  // [message, expected rating or null]
  ['5', 5],
  ['⭐⭐⭐', 3],
  ['★★★★★', 5],
  ['4/5', 4],
  ['4 stars', 4],
  ['rating: 5', 5],
  ['five', 5],
  ['three', 3],
  // Must NOT be treated as ratings (baseline over-matches all of these):
  ['I have 2 questions', null],
  ['order 5 please', null],
  ['⭐', 1], // a single star IS a rating (stars-only message)
  ['thanks ⭐⭐⭐ great service', null],
  ['my rating is 5', null],
  ['two tickets please', null],
  ['I waited 3 hours', null],
  ['hello', null],
];

for (const [message, expected] of cases) {
  test(`F-WA-18: parseRating(${JSON.stringify(message)}) === ${expected}`, () => {
    assert.equal(parseRating(message), expected);
  });
}

test('F-WA-18: feedback regexes are anchored (full-message matches only)', () => {
  assert.ok(starOnly.source.startsWith('^') && starOnly.source.endsWith('$'));
  assert.ok(numMatch.source.startsWith('^') && numMatch.source.endsWith('$'));
  assert.ok(wordMatch.source.startsWith('^') && wordMatch.source.endsWith('$'));
});
