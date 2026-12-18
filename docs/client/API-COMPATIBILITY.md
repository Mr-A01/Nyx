# API compatibility

The client speaks NYX API v3 only. Compatibility probe:
`GET /api/v3/health` (envelope `{ok,data,error}`, `data.protocol === 3`,
`data.data_writable` checked) then `GET /api/v3/ops/info`; after login,
`GET /api/v3/auth/me`. Auth is a bearer session token sent as a header by
the Rust layer. Realtime uses `messages/wait` long-poll + `events/poll`;
the unauthenticated SSE stream is never used. Server-returned absolute URLs
are ignored in favour of the pinned profile base.
