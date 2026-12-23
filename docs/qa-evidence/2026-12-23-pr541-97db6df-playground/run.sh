#!/bin/bash
# usage: run.sh <tag> <worktree> <port>
TAG=$1; WT=$2; PORT=$3; HERE=/Users/handl/.buzz/.scratch/540
SHA=$(git -C "$WT" rev-parse --short=7 HEAD)
echo "$TAG $SHA dirty=$(git -C "$WT" status --porcelain | wc -l | tr -d ' ')"
node /Users/handl/.npm/_npx/16ea9cb1c51829fa/node_modules/@wp-playground/cli/wp-playground.js server --port="$PORT" \
  --mount="$WT:/wordpress/wp-content/plugins/handl-ai-connector-access-control" \
  --mount="$HERE/mu:/wordpress/wp-content/mu-plugins" \
  --blueprint=/Users/handl/.buzz/.scratch/train-dec-11/bp.json > "$HERE/$TAG-server.log" 2>&1 &
PID=$!
for i in $(seq 1 120); do
  grep -q "WordPress is running" "$HERE/$TAG-server.log" && break
  kill -0 $PID 2>/dev/null || { tail -20 "$HERE/$TAG-server.log"; exit 1; }
  sleep 1
done
node "$HERE/cap.js" "$TAG" "http://127.0.0.1:$PORT" "$HERE/out" "$SHA"
kill $PID 2>/dev/null; wait $PID 2>/dev/null
