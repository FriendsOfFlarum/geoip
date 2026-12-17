import app from 'flarum/common/app';
import flagCodes from './bundledFlagCodes';

export default function getFlagEmojiUrl(countryCode: string): string | null {
  const code = countryCode?.toUpperCase();
  if (!flagCodes.has(code)) return null;

  return `${app.forum.attribute('assetsBaseUrl')}/extensions/fof-geoip/flags/${code}.png`;
}
