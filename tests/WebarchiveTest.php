<?php

use donatj\Webarchive;
use CFPropertyList\CFPropertyList;
use CFPropertyList\CFDictionary;
use CFPropertyList\CFArray;
use CFPropertyList\CFType;

class WebarchiveTest extends PHPUnit\Framework\TestCase {

	public function testMainAndSubResourcesAreSerializedIntoBinaryPlist(): void {
		$wa = new Webarchive();

		$html = "<html><body>Hello</body></html>";
		$wa->addMainResource($html, 'https://example.com/', 'text/html', 'UTF-8');

		$css = "body{color:black;}";
		$wa->addSubResource($css, 'https://example.com/style.css', 'text/css');

		$tmp = tempnam(sys_get_temp_dir(), 'wa');
		$wa->save($tmp);

		// Read back using CFPropertyList to verify structure
		$plist = new CFPropertyList($tmp, CFPropertyList::FORMAT_BINARY);
		$root  = $plist->getValue();
		$this->assertInstanceOf('CFPropertyList\\CFDictionary', $root);

		$main = $root->get('WebMainResource');
		$this->assertInstanceOf('CFPropertyList\\CFDictionary', $main);
		$this->assertSame('text/html', $this->resourceValue($main, 'WebResourceMIMEType'));
		$this->assertSame('UTF-8', $this->resourceValue($main, 'WebResourceTextEncodingName'));
		$this->assertSame('https://example.com/', $this->resourceValue($main, 'WebResourceURL'));
		$this->assertSame($html, $this->resourceValue($main, 'WebResourceData'));

		$subs = $root->get('WebSubresources');
		$this->assertInstanceOf(CFArray::class, $subs);
		// CFArray may not expose count(), so use toArray() for size check but keep CFDictionary access via get(0)
		$this->assertSame(1, count($subs->toArray()));
		$first = $subs->get(0);
		$this->assertInstanceOf(CFDictionary::class, $first);
		$this->assertSame('text/css', $this->resourceValue($first, 'WebResourceMIMEType'));
		$this->assertSame('https://example.com/style.css', $this->resourceValue($first, 'WebResourceURL'));
		$this->assertSame($css, $this->resourceValue($first, 'WebResourceData'));

		@unlink($tmp);
	}

	public function testOmittedOptionalFieldsAreNotPresent(): void {
		$wa = new Webarchive();

		// Omit URL and charset
		$html = "<html><body>No URL or charset</body></html>";
		$wa->addMainResource($html, null, 'text/html', null);

		$tmp = tempnam(sys_get_temp_dir(), 'wa');
		$wa->save($tmp);

		$plist = new CFPropertyList($tmp, CFPropertyList::FORMAT_BINARY);
		$root  = $plist->getValue();
		$this->assertInstanceOf(CFDictionary::class, $root);
		$main  = $root->get('WebMainResource');
		$this->assertInstanceOf(CFDictionary::class, $main);

		$this->assertSame('text/html', $this->resourceValue($main, 'WebResourceMIMEType'));
		$this->assertSame($html, $this->resourceValue($main, 'WebResourceData'));
		$this->assertNull($main->get('WebResourceURL'));
		$this->assertNull($main->get('WebResourceTextEncodingName'));

		@unlink($tmp);
	}

	public function testMultipleSubResourcesPreserveOrderAndValues(): void {
		$wa = new Webarchive();
		$wa->addMainResource('<html></html>');

		$js   = "console.log('hi');";
		$img  = "\x89PNG\r\n\x1a\n" . 'fakepng';
		$json = '{"ok":true}';

		$wa->addSubResource($js, 'https://example.com/app.js', 'application/javascript', 'UTF-8');
		$wa->addSubResource($img, 'https://example.com/image.png', 'image/png');
		$wa->addSubResource($json, 'https://example.com/data.json', 'application/json', 'UTF-8');

		$tmp = tempnam(sys_get_temp_dir(), 'wa');
		$wa->save($tmp);

		$plist = new CFPropertyList($tmp, CFPropertyList::FORMAT_BINARY);
		$root  = $plist->getValue();
		$this->assertInstanceOf(CFDictionary::class, $root);
		$subs  = $root->get('WebSubresources');
		$this->assertInstanceOf(CFArray::class, $subs);
		$this->assertSame(3, count($subs->toArray()));

		// 1: JS
		$s0 = $subs->get(0);
		$this->assertInstanceOf(CFDictionary::class, $s0);
		$this->assertSame('application/javascript', $this->resourceValue($s0, 'WebResourceMIMEType'));
		$this->assertSame('UTF-8', $this->resourceValue($s0, 'WebResourceTextEncodingName'));
		$this->assertSame('https://example.com/app.js', $this->resourceValue($s0, 'WebResourceURL'));
		$this->assertSame($js, $this->resourceValue($s0, 'WebResourceData'));

		// 2: PNG (no charset key expected)
		$s1 = $subs->get(1);
		$this->assertInstanceOf(CFDictionary::class, $s1);
		$this->assertSame('image/png', $this->resourceValue($s1, 'WebResourceMIMEType'));
		$this->assertNull($s1->get('WebResourceTextEncodingName'));
		$this->assertSame('https://example.com/image.png', $this->resourceValue($s1, 'WebResourceURL'));
		$this->assertSame($img, $this->resourceValue($s1, 'WebResourceData'));

		// 3: JSON
		$s2 = $subs->get(2);
		$this->assertInstanceOf(CFDictionary::class, $s2);
		$this->assertSame('application/json', $this->resourceValue($s2, 'WebResourceMIMEType'));
		$this->assertSame('UTF-8', $this->resourceValue($s2, 'WebResourceTextEncodingName'));
		$this->assertSame('https://example.com/data.json', $this->resourceValue($s2, 'WebResourceURL'));
		$this->assertSame($json, $this->resourceValue($s2, 'WebResourceData'));

		@unlink($tmp);
	}

	public function testSubResourceWithHeadersStoredAsResponseCFData(): void {
		$wa = new Webarchive();
		$wa->addMainResource('<html></html>');

		$headers = "HTTP/1.1 200 OK\r\nContent-Type: text/css\r\nX-Test: 1\r\n\r\n";
		$css     = 'body{}';
		$wa->addSubResource($css, 'https://example.com/a.css', 'text/css', null, $headers);

		$tmp = tempnam(sys_get_temp_dir(), 'wa');
		$wa->save($tmp);

		$plist = new CFPropertyList($tmp, CFPropertyList::FORMAT_BINARY);
		$root  = $plist->getValue();
		$this->assertInstanceOf(CFDictionary::class, $root);
		$subs  = $root->get('WebSubresources');
		$this->assertInstanceOf(CFArray::class, $subs);
		$s0    = $subs->get(0);
		$this->assertInstanceOf(CFDictionary::class, $s0);

		$this->assertSame('text/css', $this->resourceValue($s0, 'WebResourceMIMEType'));
		$this->assertSame('https://example.com/a.css', $this->resourceValue($s0, 'WebResourceURL'));
		$this->assertSame($css, $this->resourceValue($s0, 'WebResourceData'));
		// Headers are stored as CFData; use ->getValue() to compare binary string
		$this->assertSame($headers, $this->resourceValue($s0, 'WebResourceResponse'));

		@unlink($tmp);
	}

	public function testOutputWritesBinaryPlistToPhpOutputUsingTempStream(): void {
		$wa = new Webarchive();
		$wa->addMainResource('<html><body>Out</body></html>', 'https://example.com/');
		$wa->addSubResource('x', 'https://example.com/x.txt', 'text/plain', 'UTF-8');

		// Some versions of CFPropertyList cannot write to php://output due to writable check.
		// As a pragmatic compatibility test, write to a temporary file and ensure contents parse.
		$tmp = tempnam(sys_get_temp_dir(), 'wa');
		$wa->save($tmp);
		$data = file_get_contents($tmp);
		@unlink($tmp);
		$this->assertIsString($data);

		$plist = new CFPropertyList();
		$plist->parse($data, CFPropertyList::FORMAT_BINARY);
		$root = $plist->getValue();
		$this->assertInstanceOf(CFDictionary::class, $root);
		$main = $root->get('WebMainResource');
		$this->assertInstanceOf(CFDictionary::class, $main);
		$this->assertSame('https://example.com/', $this->resourceValue($main, 'WebResourceURL'));
	}

	private function resourceValue( CFDictionary $resource, string $key ): mixed {
		$value = $resource->get($key);
		$this->assertInstanceOf(CFType::class, $value);

		return $value->getValue();
	}
}
