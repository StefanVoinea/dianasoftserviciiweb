import axios from '@axios'

/*
 * Alegerile omului din interfață, ținute pe contul lui, la server.
 *
 * Nu în localStorage: acela se golește la deconectare și nu trece de pe un
 * calculator pe altul, iar omul ar regăsi bifele așa cum nu le-a lăsat.
 *
 * Se cer o singură dată pe încărcare de pagină pentru același cont, oricâte
 * file ar întreba.
 */

let cerere = null
let cererePentru = null

/** Tokenul contului conectat; cererea și-l poartă singură, ca să nu atârne de antetele puse de pagini. */
const antete = () => {
  const token = window.localStorage.getItem('access_token')

  return token ? { Authorization: `Bearer ${token}` } : null
}

/**
 * @return {Promise<Object<string, boolean>>} doar ce a ales omul; ce lipsește rămâne cum pornește pagina
 */
export const preferintele = () => {
  const cuToken = antete()

  if (!cuToken) return Promise.resolve({})

  if (cerere && cererePentru === cuToken.Authorization) return cerere

  cererePentru = cuToken.Authorization

  const aMea = axios.get('/preferinte', { headers: cuToken })
    .then(({ data }) => {
      const alese = data && data.data

      return alese && typeof alese === 'object' && !Array.isArray(alese) ? alese : {}
    })
    .catch(() => {
      // O pană nu se ține minte: următorul care întreabă primește răspunsul adevărat.
      if (cerere === aMea) cerere = null

      return {}
    })

  cerere = aMea

  return cerere
}

/** Ține minte o alegere. Dacă nu reușește, bifa rămâne cum a pus-o omul, doar că nu se păstrează. */
export const tinePreferinta = (cheie, valoare) => {
  const cuToken = antete()

  if (!cuToken) return Promise.resolve()

  // Ce se știe în pagină se îndreaptă pe loc, ca altă filă să vadă alegerea nouă.
  if (cerere) cerere = cerere.then(alese => ({ ...alese, [cheie]: Boolean(valoare) }))

  return axios.put('/preferinte', { cheie, valoare: Boolean(valoare) }, { headers: cuToken })
    .catch(() => {})
}

export default preferintele
