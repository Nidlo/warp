// Scenario 1 - public/anon discovery reads.
//
// Mimics a browsing prospect who hasn't signed up yet - the lightest,
// highest-volume traffic pattern. Three query types weighted by how
// often they fire in real prod:
//
//   60% - designers(specialization: ...)         primary feed
//   20% - specializations                         filter chip refresh
//   20% - countries(activeOnly: true)             country picker on auth page

import http from 'k6/http';
import { BASE, gqlHeaders, scenarioTag } from '../common/config.js';
import { expectGqlOk } from '../common/checks.js';
import { SPECIALIZATIONS, pick } from '../common/data.js';

const Q_DESIGNERS = `
  query Designers($input: SearchDesignersInput, $first: Int) {
    designers(input: $input, first: $first) {
      edges {
        node {
          id
          displayName
          slug
          specializations
          rating
          city
        }
      }
      pageInfo { hasNextPage endCursor }
    }
  }
`;

const Q_SPECIALIZATIONS = `query { specializations { id name slug isQuickFilter } }`;

const Q_COUNTRIES = `query { countries(activeOnly: true) { code name phoneCode } }`;

function queryDesigners() {
  const body = JSON.stringify({
    query: Q_DESIGNERS,
    variables: {
      input: { specialization: pick(SPECIALIZATIONS) },
      first: 20,
    },
  });
  return http.post(`${BASE.api}/graphql`, body, {
    headers: gqlHeaders(),
    ...scenarioTag('discovery'),
  });
}

function querySpecializations() {
  return http.post(`${BASE.api}/graphql`, JSON.stringify({ query: Q_SPECIALIZATIONS }), {
    headers: gqlHeaders(),
    ...scenarioTag('discovery'),
  });
}

function queryCountries() {
  return http.post(`${BASE.api}/graphql`, JSON.stringify({ query: Q_COUNTRIES }), {
    headers: gqlHeaders(),
    ...scenarioTag('discovery'),
  });
}

export default function discovery() {
  const r = Math.random();
  let res;
  let label;
  if (r < 0.6) {
    res = queryDesigners();
    label = 'designers';
  } else if (r < 0.8) {
    res = querySpecializations();
    label = 'specializations';
  } else {
    res = queryCountries();
    label = 'countries';
  }
  expectGqlOk(res, `discovery.${label}`);
}
