package model

import (
	"errors"
	"unicode/utf8"
)

const MaxContentRunes = 120

var (
	ErrEmptyContent   = errors.New("content must not be empty")
	ErrContentTooLong = errors.New("content exceeds 120 characters")
)

type Bottle struct {
	ID       uint32 `json:"id"`
	SenderID int32  `json:"senderId"`
	SendTime int32  `json:"sendTime"`
	Content  string `json:"content"`
}

func ValidateContent(s string) error {
	n := utf8.RuneCountInString(s)
	if n == 0 {
		return ErrEmptyContent
	}
	if n > MaxContentRunes {
		return ErrContentTooLong
	}
	return nil
}
