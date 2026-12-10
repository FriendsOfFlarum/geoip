import { describe, it, expect, beforeAll } from '@jest/globals';

/**
 * IP2Location.io asks for a visible statement when it is used without a key
 * or on its Free plan, so the information modal shows one for every record
 * whose dataProvider is the API.
 */
describe('isIP2LocationIOProvider', () => {
  let isIP2LocationIOProvider: (provider: string | null | undefined) => boolean;

  beforeAll(async () => {
    ({ default: isIP2LocationIOProvider } = await import('../../src/common/util/isIP2LocationIOProvider'));
  });

  it('recognises the API host the service records', () => {
    expect(isIP2LocationIOProvider('https://api.ip2location.io')).toBe(true);
    expect(isIP2LocationIOProvider('https://api.ip2location.io/')).toBe(true);
  });

  it('does not credit other providers', () => {
    expect(isIP2LocationIOProvider('http://ip-api.com')).toBe(false);
    expect(isIP2LocationIOProvider('https://api.internetdata.io')).toBe(false);
    expect(isIP2LocationIOProvider('DBIP-City-Lite')).toBe(false);
    expect(isIP2LocationIOProvider('GeoLite2-City')).toBe(false);
  });

  it('handles a missing provider', () => {
    expect(isIP2LocationIOProvider(null)).toBe(false);
    expect(isIP2LocationIOProvider(undefined)).toBe(false);
    expect(isIP2LocationIOProvider('')).toBe(false);
  });
});
