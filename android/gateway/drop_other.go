//go:build !linux

package main

import "errors"

func restrictPrivileges() error { return errors.New("only available on the router") }
