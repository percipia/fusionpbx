<?php

function parse_message($connection, $message_number, $option = null, $to_charset = 'UTF-8') {
	$result = Array('messages'=>Array(),'attachments'=>Array());
	$structure = imap_fetchstructure($connection, $message_number, $option);

	if (isset($structure->parts)) {
		$flatten = parse_message_flatten($structure->parts);
	}
	else {
		$flatten = Array(1 => $structure);
	}

	foreach ($flatten as $id => $part){
		switch($part->type) {
		case TYPETEXT:
			$message = parse_message_decode_text($connection, $part, $message_number, $id, $option, $to_charset);
			$result['messages'][] = $message;
			break;

		case TYPEAPPLICATION: case TYPEAUDIO: case TYPEIMAGE: case TYPEVIDEO: case TYPEOTHER:
			$attachment = parse_message_decode_attach($connection, $part, $message_number, $id, $option);
			if($attachment){
				$result['attachments'][] = $attachment;
			}
			break;

		case TYPEMULTIPART: case TYPEMESSAGE:
			break;
		}
	}

	return $result;
}

function parse_message_decode_text($connection, &$part, $message_number, $id, $option, $to_charset){
	$msg = parse_message_fetch_body($connection, $part, $message_number, $id, $option);

	if($msg && $to_charset){
		$charset = '';
		if(isset($part->parameters) && count($part->parameters)) {
			foreach ($part->parameters as $parameter){
				if($parameter->attribute == 'CHARSET') {
					$charset = $parameter->value;
					break;
				}
			}
		}
		if($charset){
			if ($charset === 'windows-1256') {
				$msg = iconv('windows-1256', 'utf-8', $msg);
			} else {
				$msg = mb_convert_encoding($msg, $to_charset, $charset);
			}
		}
		$msg = trim($msg);
	}

	return Array(
		'data' => $msg,
		'type' => parse_message_get_type($part),
		'size' => strlen($msg),
	);
}

function parse_message_decode_attach($connection, &$part, $message_number, $id, $option){
	$filename = false;

	if($part->ifdparameters) {
		foreach($part->dparameters as $object) {
			if(strtolower($object->attribute) == 'filename') {
				$filename = $object->value;
				break;
			}
		}
	}

	if($part->ifparameters) {
		foreach($part->parameters as $object) {
			if(strtolower($object->attribute) == 'name') {
				$filename = $object->value;
				break;
			}
		}
	}

	if(!$filename) {
		return false;
	}

	$body = parse_message_fetch_body($connection, $part, $message_number, $id, $option);

	return Array(
		'data' => $body,
		'type' => parse_message_get_type($part),
		'name' => $filename,
		'size' => strlen($body),
		'disposition' => $part->disposition,
	);
}

function parse_message_fetch_body($connection, &$part, $message_number, $id, $option){
	$body = imap_fetchbody($connection, $message_number, $id, $option);
	//remove the MIME header fields that are returned with the stored form of a part
	$body = parse_message_strip_part_headers($body);
	if($part->encoding == ENCBASE64){
		$body = base64_decode($body);
	}
	else if($part->encoding == ENCQUOTEDPRINTABLE){
		$body = quoted_printable_decode($body);
	}
	return $body;
}

function parse_message_get_type(&$part){
	$types = Array(
		TYPEMESSAGE     => 'message',
		TYPEMULTIPART   => 'multipart',
		TYPEAPPLICATION => 'application',
		TYPEAUDIO       => 'audio',
		TYPEIMAGE       => 'image',
		TYPETEXT        => 'text',
		TYPEVIDEO       => 'video',
		TYPEMODEL       => 'model',
		TYPEOTHER       => 'other',
	);

	return $types[$part->type] . '/' . strtolower($part->subtype);
}

function parse_message_flatten(&$structure, &$result = array(), $prefix = '', $index = 1, $fullPrefix = true) {
	foreach ($structure as $part) {
		if(isset($part->parts)) {
			if($part->type == TYPEMESSAGE) {
				parse_message_flatten($part->parts, $result, $prefix.$index.'.', 0, false);
			}
			elseif($fullPrefix) {
				parse_message_flatten($part->parts, $result, $prefix.$index.'.');
			}
			else {
				parse_message_flatten($part->parts, $result, $prefix);
			}
		}
		else {
			$result[$prefix.$index] = $part;
		}
		$index++;
	}
	return $result;
}

/**
 * Remove the MIME header fields that are returned with the stored form of a message part.
 *
 * A part fetched from an IMAP server can be returned in its stored form which includes the
 * MIME header fields of the part, for example:
 *
 *     Content-Type: text/plain; charset="UTF-8"
 *
 *     Good afternoon, please REFAX the referral with up to date imaging attached.
 *
 * Those header fields are not part of the message content and must not be printed on the fax
 * cover page, so they are removed here. The content is returned unchanged when it does not
 * start with a recognized MIME header block (a name followed by a colon on every line, at
 * least one known MIME header field and a blank line ending the block).
 *
 * @param string|false $body Raw part content as fetched from the server
 *
 * @return string|false The content without any leading MIME header fields
 */
function parse_message_strip_part_headers($body) {
	if (!is_string($body) || $body === '') {
		return $body;
	}

	//split into lines and line endings so the content that follows can be returned unchanged
	$segments = preg_split('/(\r\n|\r|\n)/', $body, -1, PREG_SPLIT_DELIM_CAPTURE);
	if ($segments === false) {
		return $body;
	}
	$total = sizeof($segments);

	//read the leading header fields, a folded value continues on a line that starts with white space
	$mime_header_found = false;
	$header_count = 0;
	$position = 0;
	while ($position < $total) {
		$line = $segments[$position];
		if ($line === '') {
			break; //the blank line that ends the header fields
		}
		if (preg_match('/^[ \t]/', $line)) {
			$position += 2; //folded value of the previous header field
			continue;
		}
		if (!preg_match('/^([A-Za-z][A-Za-z0-9!#$%&\'*+.^_`|~-]*)[ \t]*:/', $line, $matches)) {
			return $body; //not a header field, keep the content as it is
		}
		if (in_array(strtolower($matches[1]), array('content-type', 'content-transfer-encoding', 'content-disposition', 'content-id', 'content-description', 'mime-version'), true)) {
			$mime_header_found = true;
		}
		$header_count++;
		$position += 2; //move past the line and its line ending
	}

	//keep the content when it holds no known MIME header field
	if (!$mime_header_found || $header_count === 0) {
		return $body;
	}

	//skip the blank line or lines that separate the header fields from the content
	while ($position < $total && $segments[$position] === '') {
		$position += 2;
	}

	//return the content, an empty string when the part holds only header fields
	return implode('', array_slice($segments, $position));
}

