import 'package:flutter/services.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';

import '../../../core/config/app_environment.dart';

class LastOriginPreferences {
  static const _storage = FlutterSecureStorage();
  Future<void> _pendingWrite = Future.value();

  String _key(int passengerId) =>
      'last_origin.${Uri.encodeComponent(AppEnvironmentConfig.apiBaseUrl)}.$passengerId';

  Future<int?> read(int passengerId) async {
    await _pendingWrite;
    try {
      return int.tryParse(await _storage.read(key: _key(passengerId)) ?? '');
    } on PlatformException {
      return null;
    } on MissingPluginException {
      return null;
    }
  }

  Future<void> write(int passengerId, int originId) {
    // Preserve the passenger's final choice when they switch cities quickly.
    return _pendingWrite = _pendingWrite.then((_) async {
      try {
        await _storage.write(key: _key(passengerId), value: '$originId');
      } on PlatformException {
        // The current session can still use its in-memory selection.
      } on MissingPluginException {
        // Storage may be unavailable on this device.
      }
    });
  }
}
