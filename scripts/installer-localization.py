"""Read the same shipped JSON UI catalogs before PHP/database setup. No imported code."""
import hashlib
import json
import re
from pathlib import Path


def unique_pairs(pairs):
    result = {}
    for key, value in pairs:
        if key in result:
            raise ValueError('language_pack_duplicate_key')
        result[key] = value
    return result


class InstallerCatalog:
    def __init__(self, root: Path):
        self.root = root
        self.metadata = self.read(root / 'lang/catalogs/packs.json')
        self.source = self.read(root / 'lang/catalogs/community.source.json')

    @staticmethod
    def read(path):
        raw = path.read_bytes()
        if len(raw) > 2097152:
            raise ValueError('language_pack_size_or_encoding')
        return json.loads(raw.decode('utf-8'), object_pairs_hook=unique_pairs)

    def enabled(self):
        return {code: item for code, item in self.metadata.items() if item['enabled']}

    def messages(self, locale):
        if locale not in self.enabled():
            raise ValueError('language_pack_disabled')
        messages = dict(self.source['messages'])
        seen, chain = set(), []
        while locale:
            if locale in seen or locale not in self.metadata:
                raise ValueError('language_pack_fallback_cycle_or_missing')
            if not re.fullmatch(r'[a-z]{2,3}(?:_[A-Z][a-z]{3})?(?:_(?:[A-Z]{2}|[0-9]{3}))?', locale):
                raise ValueError('language_pack_metadata')
            seen.add(locale)
            meta = self.metadata[locale]
            if not meta['enabled']:
                break
            raw = (self.root / f'lang/packs/{locale}.json').read_bytes()
            if hashlib.sha256(raw).hexdigest() != meta['sha256']:
                raise ValueError('language_base_integrity')
            pack = self.read(self.root / f'lang/packs/{locale}.json')
            if pack['locale'] != locale or pack['schema_version'] != 1 or pack['catalog_version'] != 1:
                raise ValueError('language_pack_schema')
            chain.append(pack['messages'].get('community', {}))
            locale = meta['fallback']
        for values in reversed(chain):
            messages.update({k: v for k, v in values.items() if isinstance(v, str) and v.strip()})
        return messages

    def translate(self, source, locale):
        key = self.source['aliases'].get(source)
        return self.messages(locale).get(key, source)
