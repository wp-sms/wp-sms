import React, { useLayoutEffect, useRef } from 'react'

/**
 * Where the "Try WSMS 8.0" notice stands on this page. PHP prints it with WordPress's own
 * notices, above the whole app (views/components/notices/v8-ready.php); this moves it into
 * the content, above WSMS's notices, with its links and its window still working.
 */
export default function V8NoticeSlot() {
  const slot = useRef(null)

  useLayoutEffect(() => {
    document.querySelectorAll('#wpbody-content > .wsms-v8').forEach((notice) => slot.current.appendChild(notice))
  }, [])

  return <div ref={slot} />
}
