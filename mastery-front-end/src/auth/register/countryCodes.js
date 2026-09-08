export const COUNTRY_CODES = [
  { code: '+20', iso: 'eg', name: 'Egypt', flag: '🇪🇬' },
  { code: '+966', iso: 'sa', name: 'Saudi Arabia', flag: '🇸🇦' },
  { code: '+971', iso: 'ae', name: 'United Arab Emirates', flag: '🇦🇪' },
  { code: '+965', iso: 'kw', name: 'Kuwait', flag: '🇰🇼' },
  { code: '+974', iso: 'qa', name: 'Qatar', flag: '🇶🇦' },
  { code: '+973', iso: 'bh', name: 'Bahrain', flag: '🇧🇭' },
  { code: '+968', iso: 'om', name: 'Oman', flag: '🇴🇲' },
  { code: '+962', iso: 'jo', name: 'Jordan', flag: '🇯🇴' },
  { code: '+1', iso: 'us', name: 'United States', flag: '🇺🇸' },
  { code: '+44', iso: 'gb', name: 'United Kingdom', flag: '🇬🇧' },
]

export const ALLOWED_COUNTRY_CODES = COUNTRY_CODES.map((country) => country.code)
