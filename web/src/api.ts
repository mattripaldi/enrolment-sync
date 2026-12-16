export const SYNC_CLIENT_REV = '6279b67c'

export type Action = 'create' | 'update' | 'unchanged' | 'skip' | 'conflict'

export type Summary = Record<Action, number>

export type PreviewRow = {
  line: number
  action: Action
  reason: string
  email: string
  first_name: string
  last_name: string
  course_code: string
  role: string
  status: string
}

export type Preview = {
  token: string
  summary: Summary
  rows: PreviewRow[]
}

async function errorMessage(response: Response): Promise<string> {
  try {
    const body = (await response.json()) as { error?: string }
    if (body.error) {
      return body.error
    }
  } catch {
    // The body was not JSON.
  }
  return response.statusText || 'Request failed'
}

export async function previewImport(file: File): Promise<Preview> {
  const body = new FormData()
  body.append('file', file)
  const response = await fetch('/api/preview', { method: 'POST', body })
  if (!response.ok) {
    throw new Error(await errorMessage(response))
  }
  return (await response.json()) as Preview
}

export async function applyImport(token: string): Promise<{ applied: boolean; summary: Summary }> {
  const response = await fetch('/api/apply', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ token }),
  })
  if (!response.ok) {
    throw new Error(await errorMessage(response))
  }
  return (await response.json()) as { applied: boolean; summary: Summary }
}

export function rejectsUrl(token: string): string {
  return `/api/rejects?token=${encodeURIComponent(token)}`
}
