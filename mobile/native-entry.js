import { registerPlugin } from '@capacitor/core';
import { LocalNotifications } from '@capacitor/local-notifications';

window.ObsBackgroundGeolocation = registerPlugin('BackgroundGeolocation');
window.ObsRequestLocationNotificationPermission = async () => {
  if (window.Capacitor.getPlatform() === 'android') {
    return LocalNotifications.requestPermissions();
  }
};
