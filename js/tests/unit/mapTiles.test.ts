import { beforeAll, beforeEach, describe, expect, it, jest } from '@jest/globals';
import app from 'flarum/common/app';

const tileLayer = jest.fn(() => ({ addTo: jest.fn() }));
const map = { setView: jest.fn() };
map.setView.mockReturnValue(map);

jest.unstable_mockModule('leaflet', () => ({
  default: {
    Icon: { Default: {} },
    map: () => map,
    marker: () => ({
      addTo: () => ({ bindPopup: () => ({ openPopup: jest.fn() }) }),
    }),
    tileLayer,
  },
}));
jest.unstable_mockModule('leaflet/dist/leaflet.css', () => ({}));

describe('map tile provider', () => {
  let ZipCodeMap: typeof import('../../src/common/components/ZipCodeMap').default;

  beforeAll(async () => {
    ({ default: ZipCodeMap } = await import('../../src/common/components/ZipCodeMap'));
  });

  beforeEach(() => {
    tileLayer.mockClear();
  });

  function renderMap(settings: Record<string, string>) {
    Object.assign(app, { forum: { attribute: (key: string) => settings[key] } });
    const mapComponent = new ZipCodeMap();
    mapComponent.data = { boundingbox: ['10', '11', '20', '21'], display_name: 'Test location' };
    mapComponent.configMap({ dom: document.createElement('div') } as Parameters<typeof mapComponent.configMap>[0]);
  }

  it('uses the configured tiles and escapes the additional attribution', () => {
    renderMap({ geoipTileUrl: '/tiles/{z}/{x}/{y}.png', geoipTileAttribution: 'Map & Co <2026>' });

    expect(tileLayer).toHaveBeenCalledWith('/tiles/{z}/{x}/{y}.png', {
      attribution: expect.stringMatching(/OpenStreetMap.*Map &amp; Co &lt;2026&gt;/),
      referrerPolicy: 'origin',
    });
  });

  it('restores OpenStreetMap and its credit when the custom URL is cleared', () => {
    renderMap({ geoipTileUrl: '', geoipTileAttribution: 'Previous provider' });

    expect(tileLayer).toHaveBeenCalledWith('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
      attribution: expect.stringMatching(/OpenStreetMap<\/a> contributors$/),
      referrerPolicy: 'origin',
    });
  });
});
