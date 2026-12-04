-- wrk script: POST one server function call. Set FN and BODY with environment variables.
wrk.method = "POST"
wrk.body = os.getenv("BODY")
for k, v in string.gmatch(os.getenv("HEADERS") or "", "([^:|]+):%s*([^|]+)") do
  wrk.headers[k] = v
end
