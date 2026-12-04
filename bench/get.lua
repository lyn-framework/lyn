-- wrk script: GET with headers from the HEADERS environment variable ("Name: value|Name: value").
for k, v in string.gmatch(os.getenv("HEADERS") or "", "([^:|]+):%s*([^|]+)") do
  wrk.headers[k] = v
end
