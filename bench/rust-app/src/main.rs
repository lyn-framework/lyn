use std::fmt::Write as FmtWrite;
use std::io::{BufRead, BufReader, Read, Write};
use std::net::{TcpListener, TcpStream};
use std::sync::{mpsc, Arc, Mutex};
use std::thread;

struct Product {
    name: String,
    price: i64,
    stock: i64,
}

fn products() -> Vec<Product> {
    let mut out = Vec::with_capacity(50);
    for i in 1..=50_i64 {
        out.push(Product {
            name: format!("Product {}", i),
            price: 199 + i * 37,
            stock: (i * 7) % 13,
        });
    }
    out
}

fn render_shop_page() -> String {
    let items = products();
    let mut html = String::with_capacity(5120);
    html.push_str(
        "<!doctype html><html lang=\"en\"><head><meta charset=\"utf-8\"><title>Shop</title></head><body>\
         <main class=\"shop\"><h1>Shop</h1>\
         <table class=\"products\"><thead><tr><th>Name</th><th>Price</th><th>Stock</th></tr></thead><tbody>",
    );
    for p in &items {
        let dollars = p.price / 100;
        let cents = p.price % 100;
        let _ = write!(
            html,
            "<tr><td>{}</td><td>${}.{:02}</td><td>",
            p.name, dollars, cents
        );
        if p.stock > 0 {
            let _ = write!(html, "{} left</td></tr>", p.stock);
        } else {
            html.push_str("Sold out</td></tr>");
        }
    }
    html.push_str(
        "</tbody></table>\
         <section class=\"cart\"><p>Items: 0</p><button class=\"inc\">+1</button>\
         <button class=\"add\">Add to cart</button><p>Total: 0</p></section>\
         </main></body></html>",
    );
    html
}

fn parse_two_ints(body: &str) -> Option<(i64, i64)> {
    let start = body.find("\"args\"")?;
    let rest = &body[start..];
    let lb = rest.find('[')?;
    let rb = rest[lb..].find(']')?;
    let inner = &rest[lb + 1..lb + rb];
    let mut parts = inner.split(',');
    let a = parts.next()?.trim().parse::<i64>().ok()?;
    let b = parts.next()?.trim().parse::<i64>().ok()?;
    Some((a, b))
}

fn handle_client(mut stream: TcpStream) {
    let _ = stream.set_nodelay(true);
    let mut reader = BufReader::new(match stream.try_clone() {
        Ok(s) => s,
        Err(_) => return,
    });

    let mut req_line = String::with_capacity(128);
    let mut header_line = String::with_capacity(128);

    loop {
        req_line.clear();
        match reader.read_line(&mut req_line) {
            Ok(0) | Err(_) => return,
            Ok(_) => {}
        }

        let mut parts = req_line.split_whitespace();
        let method = parts.next().unwrap_or("");
        let path = parts.next().unwrap_or("/");
        let mut content_length: usize = 0;
        let mut keep_alive = true;

        loop {
            header_line.clear();
            match reader.read_line(&mut header_line) {
                Ok(0) | Err(_) => return,
                Ok(_) => {}
            }
            let trimmed = header_line.trim();
            if trimmed.is_empty() {
                break;
            }
            if let Some((k, v)) = trimmed.split_once(':') {
                if k.eq_ignore_ascii_case("content-length") {
                    content_length = v.trim().parse::<usize>().unwrap_or(0);
                } else if k.eq_ignore_ascii_case("connection")
                    && v.trim().eq_ignore_ascii_case("close")
                {
                    keep_alive = false;
                }
            }
        }

        let mut body_buf = vec![0u8; content_length];
        if content_length > 0 && reader.read_exact(&mut body_buf).is_err() {
            return;
        }

        let (status, content_type, resp_body) = if method == "POST" && path == "/_lyn/rpc" {
            let body_str = std::str::from_utf8(&body_buf).unwrap_or("");
            match parse_two_ints(body_str) {
                Some((product_id, qty)) if (0..=99).contains(&qty) => {
                    let total = (199 + product_id * 37) * qty;
                    (
                        "200 OK",
                        "application/json; charset=utf-8",
                        format!("{{\"ok\":true,\"result\":{}}}", total),
                    )
                }
                _ => (
                    "422 Unprocessable Entity",
                    "application/json; charset=utf-8",
                    "{\"ok\":false,\"error\":\"Invalid quantity\"}".to_string(),
                ),
            }
        } else if method == "GET" && path == "/" {
            ("200 OK", "text/html; charset=utf-8", render_shop_page())
        } else {
            ("404 Not Found", "text/plain; charset=utf-8", "Not Found".to_string())
        };

        let conn_hdr = if keep_alive { "keep-alive" } else { "close" };
        let header = format!(
            "HTTP/1.1 {}\r\nContent-Type: {}\r\nContent-Length: {}\r\nConnection: {}\r\n\r\n",
            status,
            content_type,
            resp_body.len(),
            conn_hdr
        );
        if stream.write_all(header.as_bytes()).is_err()
            || stream.write_all(resp_body.as_bytes()).is_err()
        {
            return;
        }
        if !keep_alive {
            return;
        }
    }
}

fn main() {
    let addr = std::env::args()
        .nth(1)
        .unwrap_or_else(|| "127.0.0.1:8813".to_string());
    let workers: usize = std::env::args()
        .nth(2)
        .and_then(|s| s.parse().ok())
        .unwrap_or(32);

    let listener = TcpListener::bind(&addr).expect("bind failed");
    let (tx, rx) = mpsc::channel::<TcpStream>();
    let rx = Arc::new(Mutex::new(rx));

    for _ in 0..workers {
        let rx_clone = Arc::clone(&rx);
        thread::spawn(move || loop {
            let stream = match rx_clone.lock().unwrap().recv() {
                Ok(s) => s,
                Err(_) => break,
            };
            handle_client(stream);
        });
    }

    eprintln!("rust-bench listening on http://{} ({} workers)", addr, workers);
    for stream in listener.incoming().flatten() {
        if tx.send(stream).is_err() {
            break;
        }
    }
}
