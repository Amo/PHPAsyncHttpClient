NETWORK ?= async-net
PROXY_URL ?= http://http-async-proxy:8080
SENDER_ID ?= client-a
SENDER_SECRET ?= super-secret-key-bytes
BASIC_TARGET_URL ?= http://node-delay:9090/delay?ms=300
BASIC_TOTAL_REQUESTS ?= 5000
BASIC_DRAIN_BATCH ?= 500

.PHONY: basic

basic:
	docker run --rm --network $(NETWORK) \
		-e HTTP_ASYNC_PROXY_URL=$(PROXY_URL) \
		-e HTTP_ASYNC_SENDER_ID=$(SENDER_ID) \
		-e HTTP_ASYNC_SENDER_SECRET=$(SENDER_SECRET) \
		-e BASIC_TARGET_URL=$(BASIC_TARGET_URL) \
		-e BASIC_TOTAL_REQUESTS=$(BASIC_TOTAL_REQUESTS) \
		-e BASIC_DRAIN_BATCH=$(BASIC_DRAIN_BATCH) \
		-v /Users/amaury/code/async/PHPAsyncHttpClient:/app -w /app \
		composer:2 sh -lc 'composer install && php examples/basic.php'
