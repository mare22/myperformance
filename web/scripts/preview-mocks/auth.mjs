// Mock answers for the sign-in screens in the preview harness (synthetic: no real secret, no real
// QR code). `node scripts/preview.mjs shoot --user setup --mocks scripts/preview-mocks/auth.mjs
// --routes /setup-2fa`. The "QR" is a pattern of squares drawn in currentColor, like a real one.
function fakeQr(size = 29) {
  let seed = 7
  const rand = () => ((seed = (seed * 16807) % 2147483647) / 2147483647)
  const cells = []
  const finder = (x, y) => (x < 7 && y < 7) || (x >= size - 7 && y < 7) || (x < 7 && y >= size - 7)
  for (let y = 0; y < size; y++) {
    for (let x = 0; x < size; x++) {
      let on
      if (finder(x, y)) {
        const lx = x >= size - 7 ? x - (size - 7) : x
        const ly = y >= size - 7 ? y - (size - 7) : y
        on = lx === 0 || lx === 6 || ly === 0 || ly === 6 || (lx >= 2 && lx <= 4 && ly >= 2 && ly <= 4)
      } else on = rand() > 0.5
      if (on) cells.push(`<rect x="${x}" y="${y}" width="1" height="1"/>`)
    }
  }
  return `<svg xmlns="http://www.w3.org/2000/svg" width="192" height="192" viewBox="0 0 ${size} ${size}" fill="currentColor" shape-rendering="crispEdges">${cells.join('')}</svg>`
}

export default {
  'POST /api/v1/user/two-factor-authentication': { status: 200, body: {} },
  'GET /api/v1/user/two-factor-qr-code': { svg: fakeQr(), url: 'otpauth://totp/MyPerformance:novi%40primer.test?secret=JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP&issuer=MyPerformance' },
  'GET /api/v1/user/two-factor-secret-key': { secretKey: 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP' },
  'GET /api/v1/user/two-factor-recovery-codes': [
    'k3j9x0p2qa-7d1m4n8r5t', 'p0q8w7e6r5-t4y3u2i1o9', 'a1s2d3f4g5-h6j7k8l9z0', 'm9n8b7v6c5-x4z3l2k1j0',
    'q1w2e3r4t5-y6u7i8o9p0', 'z9x8c7v6b5-n4m3a2s1d0', 'f5g6h7j8k9-l0q1w2e3r4', 't5y6u7i8o9-p0a1s2d3f4',
  ],
}
