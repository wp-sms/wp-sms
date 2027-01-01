import React from 'react'
import { render } from '@testing-library/react'
import V8NoticeSlot from '@/components/layout/V8NoticeSlot'

afterEach(() => {
  document.body.innerHTML = ''
})

test('moves the notice PHP printed above the page into the content', () => {
  document.body.innerHTML = '<div id="wpbody-content"><div class="wsms-v8"><a href="#dismiss">Dismiss</a></div><div id="root"></div></div>'
  const root = document.getElementById('root')
  const notice = document.querySelector('.wsms-v8')

  render(<V8NoticeSlot />, { container: root })

  expect(root.contains(notice)).toBe(true)
  expect(document.querySelectorAll('.wsms-v8')).toHaveLength(1)
})

test('draws nothing to see where there is no notice', () => {
  const { container } = render(<V8NoticeSlot />)

  expect(container.textContent).toBe('')
})
