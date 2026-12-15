use std::fmt::Write as FmtWrite;
use std::process::ExitCode;

use laravel::Application;
use laravel::view::Html;
use laravel::prelude::*;
use serde_json::{Value, json};

#[global_allocator]
static GLOBAL: mimalloc::MiMalloc = mimalloc::MiMalloc;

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

async fn shop_page() -> impl IntoResponse {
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
    Html::raw(html)
}

async fn rpc_add_to_cart(Json(payload): Json<Value>) -> impl IntoResponse {
    let args = payload.get("args").and_then(|v| v.as_array());
    let (Some(product_id), Some(qty)) = (
        args.and_then(|a| a.first()).and_then(|v| v.as_i64()),
        args.and_then(|a| a.get(1)).and_then(|v| v.as_i64()),
    ) else {
        return (
            StatusCode::UNPROCESSABLE_ENTITY,
            Json(json!({ "ok": false, "error": "Invalid arguments" })),
        );
    };
    if !(0..=99).contains(&qty) {
        return (
            StatusCode::UNPROCESSABLE_ENTITY,
            Json(json!({ "ok": false, "error": "Invalid quantity" })),
        );
    }
    let total = (199 + product_id * 37) * qty;
    (StatusCode::OK, Json(json!({ "ok": true, "result": total })))
}

fn web_routes(route: &mut Router) {
    route.get("/", shop_page);
}

fn api_routes(route: &mut Router) {
    route.post("/rpc", rpc_add_to_cart);
}

fn main() -> ExitCode {
    Application::configure()
        .with_routing(|routing, _| {
            routing.web(web_routes).api(api_routes);
        })
        .run()
}
