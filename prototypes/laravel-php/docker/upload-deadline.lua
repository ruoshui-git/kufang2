-- Keep the native nginx body reader on the request's entry thread.
-- This timer runs even while the client keeps resetting the idle timeout.
local deadline = ngx.thread.spawn(function()
    ngx.sleep(12)
    ngx.exit(ngx.HTTP_REQUEST_TIMEOUT)
end)
ngx.req.read_body()
ngx.thread.kill(deadline)
