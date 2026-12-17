package main

import (
	"encoding/json"
	"fmt"
	"net/http"
	"strings"
	"sync"
	"time"
)

// Hub holds the latest fingerprint and the browsers listening for the next one.
type Hub struct {
	mu      sync.Mutex
	last    Fingerprint
	clients map[chan Fingerprint]struct{}
	cors    bool
	access  *Access
}

// MaxClients is how many streams may be open at once: one for each tab, far below what would exhaust the process.
var MaxClients = 256

func NewHub(first Fingerprint, cors bool, access *Access) *Hub {
	return &Hub{last: first, clients: map[chan Fingerprint]struct{}{}, cors: cors, access: access}
}

func (h *Hub) Publish(fp Fingerprint) int {
	h.mu.Lock()
	defer h.mu.Unlock()
	h.last = fp
	for ch := range h.clients {
		select {
		case <-ch: // a slow browser gets only the newest
		default:
		}
		ch <- fp
	}
	return len(h.clients)
}

func (h *Hub) Last() Fingerprint {
	h.mu.Lock()
	defer h.mu.Unlock()
	return h.last
}

func (h *Hub) subscribe() (chan Fingerprint, Fingerprint) {
	h.mu.Lock()
	defer h.mu.Unlock()
	if len(h.clients) >= MaxClients {
		return nil, h.last
	}
	ch := make(chan Fingerprint, 1)
	h.clients[ch] = struct{}{}
	return ch, h.last
}

func (h *Hub) unsubscribe(ch chan Fingerprint) {
	h.mu.Lock()
	defer h.mu.Unlock()
	delete(h.clients, ch)
}

// Heartbeat keeps idle connections open through proxies; a variable so tests can shorten it.
var Heartbeat = 15 * time.Second

// ServeHTTP answers GET /_lyn/hmr: an event stream for EventSource, else the fingerprint as JSON (the
// same answer the PHP endpoint gives, for browsers that poll).
func (h *Hub) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	hdr := w.Header()
	hdr.Set("Vary", "Origin")
	if why := h.access.refuse(r); why != "" {
		http.Error(w, "lyn-hmr: "+why, http.StatusForbidden)
		return
	}
	if origin := r.Header.Get("Origin"); h.cors && origin != "" {
		hdr.Set("Access-Control-Allow-Origin", origin)
		hdr.Set("Access-Control-Allow-Headers", "Cache-Control, Last-Event-ID")
	}
	switch r.Method {
	case http.MethodOptions:
		w.WriteHeader(http.StatusNoContent)
		return
	case http.MethodGet, http.MethodHead:
	default:
		hdr.Set("Allow", "GET, HEAD, OPTIONS")
		http.Error(w, "method not allowed", http.StatusMethodNotAllowed)
		return
	}
	hdr.Set("Cache-Control", "no-store")
	hdr.Set("X-Content-Type-Options", "nosniff")

	flusher, canStream := w.(http.Flusher)
	if !canStream || !strings.Contains(r.Header.Get("Accept"), "text/event-stream") {
		last := h.Last()
		last.Changed = nil
		hdr.Set("Content-Type", "application/json; charset=utf-8")
		_ = json.NewEncoder(w).Encode(last)
		return
	}

	ch, last := h.subscribe()
	if ch == nil {
		http.Error(w, "lyn-hmr: too many open streams", http.StatusServiceUnavailable)
		return
	}
	hdr.Set("Content-Type", "text/event-stream; charset=utf-8")
	hdr.Set("X-Accel-Buffering", "no") // nginx: don't hold the events back
	defer h.unsubscribe(ch)
	last.Changed = nil
	if !writeEvent(w, last, true) {
		return
	}
	flusher.Flush()

	ping := time.NewTicker(Heartbeat)
	defer ping.Stop()
	for {
		select {
		case <-r.Context().Done():
			return
		case fp := <-ch:
			if !writeEvent(w, fp, false) {
				return
			}
		case <-ping.C:
			if _, err := fmt.Fprint(w, ": ping\n\n"); err != nil {
				return
			}
		}
		flusher.Flush()
	}
}

func writeEvent(w http.ResponseWriter, fp Fingerprint, first bool) bool {
	data, _ := json.Marshal(fp)
	prefix := ""
	if first {
		prefix = "retry: 1000\n" // reconnect quickly when the dev server restarts
	}
	_, err := fmt.Fprintf(w, "%sdata: %s\n\n", prefix, data)
	return err == nil
}
