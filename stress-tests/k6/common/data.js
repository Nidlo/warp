// Test data fixtures. Kept here so scenarios stay readable + data swaps
// only require editing one file.

// Realistic Ghanaian phone numbers (+233) - these are *fake* prefixes
// chosen to never collide with real-user space. requestOtp() in staging
// will accept them; the OTP itself is intercepted by Arkesel's test mode
// (no real SMS goes out).
export const TEST_PHONES = [
  '+233200000001',
  '+233200000002',
  '+233200000003',
  '+233200000004',
  '+233200000005',
  '+233200000006',
  '+233200000007',
  '+233200000008',
];

// Specializations that exist in the staging seed (per
// SpecializationSeeder). Wedding Dress + Kaba & Slit + Suit/Tuxedo are
// the highest-traffic combos in the discovery scenarios.
export const SPECIALIZATIONS = [
  'Wedding Dress',
  'Kaba & Slit',
  'Suit/Tuxedo',
  'Ankara Styles',
  'Agbada',
  'Alterations/Repairs',
];

// Cities seeded for Ghana (CitySeeder defaults).
export const CITIES = [
  'Accra', 'Kumasi', 'Takoradi', 'Tamale', 'Cape Coast', 'Tema', 'Sunyani',
];

// Order-creation blueprint stub. Real orders have richer blueprints
// (fabric, design refs, etc.) - this is a minimal shape that passes
// validation.
export const ORDER_BLUEPRINT = {
  garmentType: 'Wedding Dress',
  fabricType: 'lace',
  occasion: 'wedding',
  styleNotes: 'Stress-test order - please ignore',
  referenceImages: [],
};

// Random helpers - picking values per VU/iteration so traffic is
// realistic-looking, not always the same query.
export function pick(arr) {
  return arr[Math.floor(Math.random() * arr.length)];
}

// Deadline 30-90 days out. createOrder validates it's in the future.
export function futureDeadline() {
  const days = 30 + Math.floor(Math.random() * 60);
  const d = new Date();
  d.setUTCDate(d.getUTCDate() + days);
  return d.toISOString();
}
